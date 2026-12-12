<?php
declare(strict_types=1);

/*
 * Busca geral do site do Portal (modelo SharePoint).
 *
 * Procura em: nome e CONTEÚDO dos documentos, pastas, itens de listas, tarefas,
 * notícias e mensagens das conversas. Ignora maiúsculas e acentos ("medicacao" acha
 * "Medicação") e respeita as permissões: documento e pasta restritos, canal privado.
 *
 * O texto de cada documento é extraído uma vez e guardado em portal_doc_text
 * (txt, csv, md, html, json, xml, rtf, pdf com pdftotext, docx, xlsx, pptx, odt, ods, odp).
 * Documentos enviados antes da busca existir são indexados aos poucos, durante as
 * buscas e pelo agendador (bin/portal_flows.php).
 */

const PORTAL_SEARCH_TEXT_MAX = 300000;   // caracteres guardados por documento
const PORTAL_SEARCH_TYPES = [
    'docs' => 'Documentos',
    'folders' => 'Pastas',
    'items' => 'Itens de listas',
    'tasks' => 'Tarefas',
    'news' => 'Notícias',
    'chat' => 'Conversas',
];

function portal_search_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $pg = db_is_pgsql($pdo);
    $ref = $pg ? 'BIGINT' : 'BIGINT UNSIGNED';
    $txt = $pg ? 'TEXT' : 'LONGTEXT';
    $ts = $pg ? 'TIMESTAMP' : 'DATETIME';
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS portal_doc_text (
            document_id {$ref} NOT NULL PRIMARY KEY,
            portal_id {$ref} NOT NULL,
            version_no INT NOT NULL DEFAULT 1,
            text_norm {$txt} NOT NULL,
            text_orig {$txt} NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'ok',
            extracted_at {$ts} NOT NULL DEFAULT CURRENT_TIMESTAMP
        )" . ($pg ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'));
    } catch (Throwable $e) {
        error_log('portal_doc_text: ' . $e->getMessage());
    }
}

/** Minúsculas sem acento e com espaços simples (para comparar). */
function portal_search_norm(string $s): string
{
    $s = mb_strtolower($s, 'UTF-8');
    if (class_exists('Normalizer')) {
        $s = (string)Normalizer::normalize($s, Normalizer::FORM_D);
        $s = (string)preg_replace('/\p{Mn}+/u', '', $s);
    } else {
        $s = strtr($s, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n']);
    }
    return trim((string)preg_replace('/\s+/u', ' ', $s));
}

/** Palavras da busca (aceita "frase entre aspas"). */
function portal_search_terms(string $q): array
{
    $terms = [];
    if (preg_match_all('/"([^"]+)"|(\S+)/u', $q, $m, PREG_SET_ORDER)) {
        foreach ($m as $t) {
            $w = portal_search_norm($t[1] !== '' ? $t[1] : $t[2]);
            if (mb_strlen($w) >= 2) $terms[] = $w;
        }
    }
    return array_slice(array_values(array_unique($terms)), 0, 8);
}

/** Todas as palavras aparecem no texto? Devolve a pontuação (0 = não achou). */
function portal_search_score(string $textNorm, array $terms, float $weight = 1.0): float
{
    if ($textNorm === '' || !$terms) return 0.0;
    $score = 0.0;
    foreach ($terms as $t) {
        $n = substr_count($textNorm, $t);
        if ($n === 0) return 0.0;
        $score += 1 + min($n, 20) * 0.1;
    }
    return $score * $weight;
}

/** Trecho do texto em volta da primeira palavra achada, com as palavras destacadas (HTML seguro). */
function portal_search_snippet(string $original, array $terms, int $len = 220): string
{
    $flat = trim((string)preg_replace('/\s+/u', ' ', $original));
    if ($flat === '') return '';
    $norm = portal_search_norm($flat);
    // portal_search_norm mantém o tamanho em caracteres quando só tira acentos e espaços extras
    $pos = null;
    foreach ($terms as $t) {
        $p = mb_strpos($norm, $t);
        if ($p !== false && ($pos === null || $p < $pos)) $pos = $p;
    }
    $start = max(0, ($pos ?? 0) - (int)($len / 3));
    $piece = mb_substr($flat, $start, $len);
    $pieceNorm = mb_substr($norm, $start, $len);
    // Marca os trechos achados usando as posições no texto normalizado
    $marks = [];
    foreach ($terms as $t) {
        $off = 0;
        while (($p = mb_strpos($pieceNorm, $t, $off)) !== false) {
            $marks[] = [$p, mb_strlen($t)];
            $off = $p + mb_strlen($t);
        }
    }
    usort($marks, static fn($a, $b) => $a[0] <=> $b[0]);
    $out = '';
    $cur = 0;
    foreach ($marks as [$p, $l]) {
        if ($p < $cur) continue;
        $out .= e(mb_substr($piece, $cur, $p - $cur)) . '<mark>' . e(mb_substr($piece, $p, $l)) . '</mark>';
        $cur = $p + $l;
    }
    $out .= e(mb_substr($piece, $cur));
    return ($start > 0 ? '… ' : '') . $out . ($start + $len < mb_strlen($flat) ? ' …' : '');
}

/* ---------- Extração de texto dos documentos ---------- */

function portal_search_xml_text(string $xml): string
{
    $xml = (string)preg_replace('/<(w:p|w:br|a:p|text:p|text:h|row|si|w:tab)\b[^>]*>/', "\n", $xml);
    return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** Extrai o texto de um arquivo. '' quando o tipo não é suportado. */
function portal_search_extract(string $path, string $name): string
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $text = '';
    try {
        if (in_array($ext, ['txt', 'csv', 'md', 'json', 'xml', 'log', 'tsv', 'ini', 'sql'], true)) {
            $text = (string)file_get_contents($path, false, null, 0, 2000000);
        } elseif (in_array($ext, ['html', 'htm'], true)) {
            $text = html_entity_decode(strip_tags((string)preg_replace('#<(script|style)\b.*?</\1>#is', ' ', (string)file_get_contents($path, false, null, 0, 2000000))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        } elseif ($ext === 'rtf') {
            $raw = (string)file_get_contents($path, false, null, 0, 2000000);
            $raw = (string)preg_replace_callback("/\\\\'([0-9a-f]{2})/i", static fn($m) => mb_convert_encoding(chr(hexdec($m[1])), 'UTF-8', 'Windows-1252'), $raw);
            $text = (string)preg_replace(['/\\\\[a-z]+-?\d* ?/i', '/[{}]/'], [' ', ''], $raw);
        } elseif ($ext === 'pdf') {
            if (function_exists('exec')) {
                $out = [];
                $code = 1;
                @exec('pdftotext -enc UTF-8 -q ' . escapeshellarg($path) . ' - 2>/dev/null', $out, $code);
                if ($code === 0) $text = implode("\n", $out);
            }
        } elseif (in_array($ext, ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'], true) && class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($path) === true) {
                $parts = [];
                for ($i = 0; $i < $zip->numFiles && $i < 2000; $i++) {
                    $n = (string)$zip->getNameIndex($i);
                    if ($n === 'word/document.xml' || preg_match('#^word/(header|footer)\d*\.xml$#', $n)
                        || $n === 'xl/sharedStrings.xml' || preg_match('#^xl/worksheets/sheet\d+\.xml$#', $n)
                        || preg_match('#^ppt/slides/slide\d+\.xml$#', $n) || $n === 'content.xml') {
                        $parts[] = portal_search_xml_text((string)$zip->getFromIndex($i));
                    }
                }
                $zip->close();
                $text = implode("\n", $parts);
            }
        }
    } catch (Throwable $e) {
        error_log('portal_search_extract ' . $name . ': ' . $e->getMessage());
    }
    if ($text !== '' && !mb_check_encoding($text, 'UTF-8')) {
        $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
    return mb_substr($text, 0, PORTAL_SEARCH_TEXT_MAX);
}

/** (Re)indexa o texto de um documento. */
function portal_search_index_doc(PDO $pdo, int $portalId, array $doc): void
{
    portal_search_ensure_schema($pdo);
    $path = portal_document_path($pdo, (int)$doc['library_id'], $portalId, (string)$doc['stored_name']);
    $text = $path !== '' ? portal_search_extract($path, (string)$doc['original_name']) : '';
    $flat = trim((string)preg_replace('/\s+/u', ' ', $text));
    $norm = portal_search_norm($flat);
    $pdo->prepare('DELETE FROM portal_doc_text WHERE document_id = ?')->execute([(int)$doc['id']]);
    $pdo->prepare('INSERT INTO portal_doc_text (document_id, portal_id, version_no, text_norm, text_orig, status) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([(int)$doc['id'], $portalId, (int)($doc['version_no'] ?? 1), $norm, $flat, $norm === '' ? 'vazio' : 'ok']);
}

function portal_search_forget_docs(PDO $pdo, array $ids): void
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return;
    portal_search_ensure_schema($pdo);
    $pdo->exec('DELETE FROM portal_doc_text WHERE document_id IN (' . implode(',', $ids) . ')');
}

/** Indexa documentos ainda sem texto (ou com versão antiga), até $seconds segundos. */
function portal_search_index_pending(PDO $pdo, ?int $portalId = null, int $seconds = 3): int
{
    portal_search_ensure_schema($pdo);
    $start = microtime(true);
    $sql = 'SELECT d.*, l.portal_id FROM portal_documents d JOIN portal_libraries l ON l.id = d.library_id
            LEFT JOIN portal_doc_text t ON t.document_id = d.id
            WHERE (t.document_id IS NULL OR t.version_no <> COALESCE(d.version_no, 1))' . ($portalId ? ' AND l.portal_id = ?' : '') . ' ORDER BY d.id LIMIT 200';
    $st = $pdo->prepare($sql);
    $st->execute($portalId ? [$portalId] : []);
    $n = 0;
    foreach ($st->fetchAll() as $d) {
        if (microtime(true) - $start > $seconds) break;
        portal_search_index_doc($pdo, (int)$d['portal_id'], $d);
        $n++;
    }
    return $n;
}

/* ---------- Busca ---------- */

/**
 * Busca no site. $types: chaves de PORTAL_SEARCH_TYPES (vazio = todas).
 * Devolve ['total' => n, 'groups' => [tipo => [resultado...]]], cada resultado com
 * title, url, meta, snippet (HTML seguro) e score.
 */
function portal_search(PDO $pdo, array $portal, array $user, ?string $role, array $acl, string $q, array $types = [], int $libraryId = 0, int $limitPerType = 30): array
{
    portal_search_ensure_schema($pdo);
    $pid = (int)$portal['id'];
    $terms = portal_search_terms($q);
    $groups = [];
    if (!$terms) return ['total' => 0, 'groups' => [], 'terms' => []];
    $want = static fn(string $t) => !$types || in_array($t, $types, true);
    $url = static fn(string $p, array $params = []) => portal_url_for($portal, $p, $params);

    if ($want('docs') || $want('folders')) {
        $libNames = [];
        $st = $pdo->prepare('SELECT id, name FROM portal_libraries WHERE portal_id = ?');
        $st->execute([$pid]);
        foreach ($st->fetchAll() as $l) $libNames[(int)$l['id']] = (string)$l['name'];
        $folders = [];
        $st = $pdo->prepare('SELECT f.* FROM portal_folders f JOIN portal_libraries l ON l.id = f.library_id WHERE l.portal_id = ?');
        $st->execute([$pid]);
        foreach ($st->fetchAll() as $f) $folders[(int)$f['id']] = $f;
        $pathOf = static function (?int $fid) use ($folders): string {
            $parts = [];
            $g = 0;
            while ($fid && isset($folders[$fid]) && $g++ < 50) {
                array_unshift($parts, (string)$folders[$fid]['name']);
                $fid = $folders[$fid]['parent_id'] !== null ? (int)$folders[$fid]['parent_id'] : null;
            }
            return implode(' / ', $parts);
        };
        if ($want('docs')) {
            $st = $pdo->prepare('SELECT d.id, d.library_id, d.folder_id, d.original_name, d.file_size, d.updated_at, d.created_at, d.version_no, t.text_norm, t.text_orig, u.name AS uploader
                                 FROM portal_documents d JOIN portal_libraries l ON l.id = d.library_id
                                 LEFT JOIN portal_doc_text t ON t.document_id = d.id LEFT JOIN users u ON u.id = d.uploaded_by
                                 WHERE l.portal_id = ?' . ($libraryId ? ' AND d.library_id = ' . (int)$libraryId : ''));
            $st->execute([$pid]);
            $res = [];
            foreach ($st->fetchAll() as $d) {
                $fid = $d['folder_id'] !== null ? (int)$d['folder_id'] : null;
                $where = trim(($libNames[(int)$d['library_id']] ?? '') . ' / ' . $pathOf($fid), ' /');
                $nameScore = portal_search_score(portal_search_norm((string)$d['original_name'] . ' ' . $where), $terms, 5.0);
                $bodyNorm = (string)($d['text_norm'] ?? '');
                $bodyScore = portal_search_score($bodyNorm, $terms);
                // Todas as palavras precisam aparecer no nome+local ou no conteúdo
                $allScore = portal_search_score(portal_search_norm((string)$d['original_name'] . ' ' . $where) . ' ' . $bodyNorm, $terms);
                if ($nameScore + $bodyScore === 0.0 && $allScore === 0.0) continue;
                if (!portal_acl_can_read_doc($acl, $d)) continue;
                $snippet = '';
                if ($bodyNorm !== '' && $bodyScore > 0) {
                    $snippet = portal_search_snippet((string)($d['text_orig'] ?? '') ?: $bodyNorm, $terms);
                }
                $res[] = [
                    'title' => (string)$d['original_name'], 'title_html' => portal_search_snippet((string)$d['original_name'], $terms, 255),
                    'url' => 'portal_file.php?doc=' . (int)$d['id'] . '&view=1',
                    'url2' => $url('docs', array_filter(['lib' => (int)$d['library_id'], 'folder' => $fid])),
                    'meta' => $where . ' · ' . portal_human_size((int)$d['file_size']) . ' · ' . portal_fmt_date($d['updated_at'] ?: $d['created_at']) . ($d['uploader'] ? ' · ' . $d['uploader'] : '') . ((int)($d['version_no'] ?? 1) > 1 ? ' · versão ' . (int)$d['version_no'] : ''),
                    'icon' => portal_file_icon((string)$d['original_name']),
                    'snippet' => $snippet,
                    'score' => $nameScore + $bodyScore + $allScore,
                ];
            }
            $groups['docs'] = $res;
        }
        if ($want('folders')) {
            $res = [];
            foreach ($folders as $f) {
                if ($libraryId && (int)$f['library_id'] !== $libraryId) continue;
                $full = ($libNames[(int)$f['library_id']] ?? '') . ' / ' . $pathOf((int)$f['id']);
                $sc = portal_search_score(portal_search_norm((string)$f['name']), $terms, 3.0) ?: portal_search_score(portal_search_norm($full), $terms);
                if ($sc === 0.0 || !portal_acl_can_see_container($acl, (int)$f['library_id'], (int)$f['id'])) continue;
                $res[] = ['title' => (string)$f['name'], 'title_html' => portal_search_snippet((string)$f['name'], $terms, 160),
                          'url' => $url('docs', ['lib' => (int)$f['library_id'], 'folder' => (int)$f['id']]), 'meta' => $full, 'icon' => '📁', 'snippet' => '', 'score' => $sc];
            }
            foreach ($libNames as $lid => $ln) {
                $sc = portal_search_score(portal_search_norm($ln), $terms, 3.0);
                if ($sc > 0 && portal_acl_can_see_container($acl, $lid, null)) {
                    $res[] = ['title' => $ln, 'title_html' => portal_search_snippet($ln, $terms, 160), 'url' => $url('docs', ['lib' => $lid]), 'meta' => 'Biblioteca', 'icon' => '📚', 'snippet' => '', 'score' => $sc];
                }
            }
            $groups['folders'] = $res;
        }
    }

    if ($want('items')) {
        $st = $pdo->prepare('SELECT i.id, i.data_json, i.updated_at, i.created_at, l.id AS list_id, l.name AS list_name FROM portal_list_items i JOIN portal_lists l ON l.id = i.list_id WHERE l.portal_id = ? ORDER BY i.id DESC LIMIT 20000');
        $st->execute([$pid]);
        $res = [];
        foreach ($st->fetchAll() as $it) {
            $data = json_decode((string)$it['data_json'], true) ?: [];
            $pairs = [];
            foreach ($data as $k => $v) if (is_scalar($v) && (string)$v !== '') $pairs[] = $k . ': ' . $v;
            $text = implode(' · ', $pairs);
            $sc = portal_search_score(portal_search_norm($text . ' ' . $it['list_name']), $terms);
            if ($sc === 0.0) continue;
            $first = (string)(array_values(array_filter(array_map('strval', $data), static fn($v) => $v !== ''))[0] ?? 'Item');
            $res[] = ['title' => $first, 'title_html' => portal_search_snippet($first, $terms, 160),
                      'url' => $url('lists', ['list' => (int)$it['list_id'], 'q' => $first]), 'meta' => 'Lista ' . $it['list_name'] . ' · ' . portal_fmt_date($it['updated_at'] ?: $it['created_at']),
                      'icon' => '📊', 'snippet' => portal_search_snippet($text, $terms), 'score' => $sc];
        }
        $groups['items'] = $res;
    }

    if ($want('tasks')) {
        $st = $pdo->prepare('SELECT t.*, u.name AS resp FROM portal_tasks t LEFT JOIN users u ON u.id = t.assigned_to WHERE t.portal_id = ? ORDER BY t.id DESC LIMIT 20000');
        $st->execute([$pid]);
        $res = [];
        foreach ($st->fetchAll() as $t) {
            $sc = portal_search_score(portal_search_norm((string)$t['title']), $terms, 3.0) ?: portal_search_score(portal_search_norm($t['title'] . ' ' . $t['description'] . ' ' . $t['resp']), $terms);
            if ($sc === 0.0) continue;
            $res[] = ['title' => (string)$t['title'], 'title_html' => portal_search_snippet((string)$t['title'], $terms, 200),
                      'url' => $url('tasks', ['q' => (string)$t['title']]),
                      'meta' => (PORTAL_TASK_STATUSES[$t['status']] ?? $t['status']) . ($t['resp'] ? ' · ' . $t['resp'] : '') . ($t['due_date'] ? ' · prazo ' . portal_flow_fmt_date((string)$t['due_date']) : ''),
                      'icon' => $t['status'] === 'concluida' ? '✅' : '🗒️', 'snippet' => portal_search_snippet((string)$t['description'], $terms), 'score' => $sc];
        }
        $groups['tasks'] = $res;
    }

    if ($want('news')) {
        $st = $pdo->prepare('SELECT n.*, u.name AS author FROM portal_news n LEFT JOIN users u ON u.id = n.author_id WHERE n.portal_id = ? ORDER BY n.id DESC LIMIT 5000');
        $st->execute([$pid]);
        $res = [];
        foreach ($st->fetchAll() as $n) {
            $body = strip_tags((string)$n['body']);
            $sc = portal_search_score(portal_search_norm((string)$n['title']), $terms, 3.0) ?: portal_search_score(portal_search_norm($n['title'] . ' ' . $body), $terms);
            if ($sc === 0.0) continue;
            $res[] = ['title' => (string)$n['title'], 'title_html' => portal_search_snippet((string)$n['title'], $terms, 200), 'url' => $url('news', ['id' => (int)$n['id']]),
                      'meta' => ($n['author'] ?: '') . ' · ' . portal_fmt_date($n['created_at'], false), 'icon' => '📰', 'snippet' => portal_search_snippet($body, $terms), 'score' => $sc];
        }
        $groups['news'] = $res;
    }

    if ($want('chat')) {
        $st = $pdo->prepare('SELECT * FROM portal_channels WHERE portal_id = ?');
        $st->execute([$pid]);
        $channels = [];
        foreach ($st->fetchAll() as $c) {
            if ($role === 'owner' || portal_user_can_access_channel($pdo, $c, (int)$user['id'])) $channels[(int)$c['id']] = $c;
        }
        $res = [];
        if ($channels) {
            $st = $pdo->prepare('SELECT * FROM portal_messages WHERE channel_id IN (' . implode(',', array_keys($channels)) . ') ORDER BY id DESC LIMIT 20000');
            $st->execute();
            foreach ($st->fetchAll() as $m) {
                $sc = portal_search_score(portal_search_norm((string)$m['message']), $terms);
                if ($sc === 0.0) continue;
                $res[] = ['title' => (string)$m['display_name'], 'title_html' => e((string)$m['display_name']),
                          'url' => $url('chat', ['channel' => (int)$m['channel_id']]),
                          'meta' => '#' . $channels[(int)$m['channel_id']]['name'] . ' · ' . portal_fmt_date($m['created_at']),
                          'icon' => '💬', 'snippet' => portal_search_snippet((string)$m['message'], $terms), 'score' => $sc + ((int)$m['id'] / 1e9)];
            }
        }
        $groups['chat'] = $res;
    }

    $total = 0;
    foreach ($groups as $k => $list) {
        usort($list, static fn($a, $b) => $b['score'] <=> $a['score']);
        $groups[$k] = ['count' => count($list), 'items' => array_slice($list, 0, $limitPerType)];
        $total += count($list);
    }
    return ['total' => $total, 'groups' => array_filter($groups, static fn($g) => $g['count'] > 0), 'terms' => $terms];
}

/** Indexa o que chegou de novo depois que a página foi entregue (não atrasa o envio). */
function portal_search_index_after_response(int $portalId): void
{
    static $registered = false;
    if ($registered || PHP_SAPI === 'cli') return;
    $registered = true;
    register_shutdown_function(static function () use ($portalId) {
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        ignore_user_abort(true);
        try { portal_search_index_pending(get_pdo(), $portalId, 20); } catch (Throwable $e) { error_log('portal_search: ' . $e->getMessage()); }
    });
}

/** Remove o texto de documentos que não existem mais. */
function portal_search_cleanup(PDO $pdo): void
{
    portal_search_ensure_schema($pdo);
    $pdo->exec('DELETE FROM portal_doc_text WHERE document_id NOT IN (SELECT id FROM portal_documents)');
}
