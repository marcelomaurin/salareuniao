<?php
declare(strict_types=1);

/*
 * Extensões do Portal: Listas (importação/exportação Excel/CSV, edição local),
 * Workflows de automação e Tarefas.
 */

const PORTAL_TASK_STATUSES = [
    'pendente'     => 'Pendente',
    'em_andamento' => 'Em andamento',
    'concluida'    => 'Concluída',
];

const PORTAL_TASK_PRIORITIES = [
    'baixa' => 'Baixa',
    'media' => 'Média',
    'alta'  => 'Alta',
];

const PORTAL_WORKFLOW_TRIGGERS = [
    'manual'            => 'Execução manual',
    'list_item_created' => 'Item adicionado em Lista',
    'list_item_updated' => 'Item atualizado em Lista',
    'task_created'      => 'Tarefa criada',
    'task_completed'    => 'Tarefa concluída',
];

const PORTAL_WORKFLOW_ACTIONS = [
    'send_email_group'  => 'Enviar e-mail para o grupo (membros do portal)',
    'send_email_custom' => 'Enviar e-mail para destinatários específicos',
    'create_task'       => 'Criar tarefa no portal',
    'post_chat'         => 'Publicar mensagem no canal do portal',
];

/* ------------------------------------------------------------------ */
/* Planilhas: Importação (.xlsx / .csv) e Exportação (.csv / .xlsx)    */
/* ------------------------------------------------------------------ */

function portal_col_letters_to_index(string $letters): int {
    $letters = strtoupper($letters);
    $idx = 0;
    for ($i = 0, $n = strlen($letters); $i < $n; $i++) {
        $idx = $idx * 26 + (ord($letters[$i]) - ord('A') + 1);
    }
    return max(0, $idx - 1);
}

/**
 * Lê uma planilha .xlsx (todas as abas ou uma aba específica) ou .csv/.tsv.
 * Retorna [['name' => string, 'headers' => string[], 'rows' => array[]], ...]
 */
function portal_parse_spreadsheet(string $filePath, string $originalName, string $onlySheet = ''): array {
    $ext = strtolower((string)pathinfo($originalName, PATHINFO_EXTENSION));

    if ($ext === 'csv' || $ext === 'tsv' || $ext === 'txt') {
        $raw = (string)file_get_contents($filePath);
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        $lines = preg_split("/\r\n|\n|\r/", $raw) ?: [];
        $first = $lines[0] ?? '';
        $delim = $ext === 'tsv' ? "\t" : (substr_count($first, ';') >= substr_count($first, ',') ? ';' : ',');
        $allRows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') continue;
            $allRows[] = str_getcsv($line, $delim);
        }
        if (!$allRows) return [];
        $headers = array_map(static fn($h, $i) => trim((string)$h) !== '' ? trim((string)$h) : ('Coluna ' . ($i + 1)), $allRows[0], array_keys($allRows[0]));
        $rows = [];
        for ($r = 1, $n = count($allRows); $r < $n; $r++) {
            $assoc = [];
            foreach ($headers as $i => $h) {
                $assoc[$h] = trim((string)($allRows[$r][$i] ?? ''));
            }
            $rows[] = $assoc;
        }
        $baseName = trim((string)pathinfo($originalName, PATHINFO_FILENAME)) ?: 'Lista';
        return [['name' => $baseName, 'headers' => $headers, 'rows' => $rows]];
    }

    if ($ext !== 'xlsx') {
        throw new RuntimeException('Formato não suportado. Envie um arquivo .xlsx ou .csv.');
    }
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Extensão ZipArchive do PHP não disponível para ler .xlsx. Use .csv.');
    }

    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) {
        throw new RuntimeException('Não foi possível abrir o arquivo Excel (.xlsx).');
    }

    try {
        // Shared strings
        $shared = [];
        $ssXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($ssXml !== false) {
            $sx = @simplexml_load_string($ssXml);
            if ($sx) {
                foreach ($sx->si as $si) {
                    if (isset($si->t)) {
                        $shared[] = (string)$si->t;
                    } else {
                        $txt = '';
                        foreach ($si->r as $r) {
                            $txt .= (string)($r->t ?? '');
                        }
                        $shared[] = $txt;
                    }
                }
            }
        }

        // Workbook sheets + relationships
        $wbXml = $zip->getFromName('xl/workbook.xml');
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wbXml === false || $relsXml === false) {
            throw new RuntimeException('Estrutura interna do arquivo .xlsx inválida.');
        }

        $wb = @simplexml_load_string($wbXml);
        $rels = @simplexml_load_string($relsXml);
        if (!$wb || !$rels) {
            throw new RuntimeException('Falha ao interpretar XML do arquivo .xlsx.');
        }

        $relMap = [];
        foreach ($rels->Relationship as $rel) {
            $id = (string)$rel['Id'];
            $target = ltrim((string)$rel['Target'], '/');
            if (!str_starts_with($target, 'xl/')) {
                $target = 'xl/' . $target;
            }
            $relMap[$id] = $target;
        }

        $sheets = [];
        foreach ($wb->sheets->sheet as $sh) {
            $name = (string)$sh['name'];
            if ($onlySheet !== '' && $name !== $onlySheet) {
                continue;
            }
            $attrs = $sh->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            $rid = (string)($attrs['id'] ?? '');
            $target = $relMap[$rid] ?? '';
            if ($target === '') continue;

            $sheetXml = $zip->getFromName($target);
            if ($sheetXml === false) continue;
            $sxml = @simplexml_load_string($sheetXml);
            if (!$sxml || !isset($sxml->sheetData)) continue;

            $grid = [];
            $maxCol = 0;
            foreach ($sxml->sheetData->row as $row) {
                $rowArr = [];
                foreach ($row->c as $c) {
                    $ref = (string)$c['r'];
                    $colLetters = preg_replace('/[0-9]+/', '', $ref) ?? 'A';
                    $colIdx = portal_col_letters_to_index($colLetters);
                    if ($colIdx > $maxCol) $maxCol = $colIdx;

                    $type = (string)$c['t'];
                    $val = '';
                    if ($type === 's') {
                        $siIdx = (int)$c->v;
                        $val = $shared[$siIdx] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $val = (string)($c->is->t ?? '');
                    } elseif ($type === 'b') {
                        $val = ((string)$c->v === '1') ? 'TRUE' : 'FALSE';
                    } else {
                        $val = (string)($c->v ?? '');
                    }
                    $rowArr[$colIdx] = trim($val);
                }
                if ($rowArr) {
                    $grid[] = $rowArr;
                }
            }

            if (!$grid) continue;
            $headers = [];
            $firstRow = $grid[0];
            for ($c = 0; $c <= $maxCol; $c++) {
                $h = trim((string)($firstRow[$c] ?? ''));
                $headers[] = $h !== '' ? $h : ('Coluna ' . ($c + 1));
            }
            $rows = [];
            for ($r = 1, $rn = count($grid); $r < $rn; $r++) {
                $assoc = [];
                $hasData = false;
                for ($c = 0; $c <= $maxCol; $c++) {
                    $v = trim((string)($grid[$r][$c] ?? ''));
                    if ($v !== '') $hasData = true;
                    $assoc[$headers[$c]] = $v;
                }
                if ($hasData) {
                    $rows[] = $assoc;
                }
            }
            $sheets[] = ['name' => $name, 'headers' => $headers, 'rows' => $rows];
        }
        return $sheets;
    } finally {
        $zip->close();
    }
}

function portal_export_list_csv(array $list, array $items): never {
    $cols = json_decode((string)$list['columns_json'], true);
    if (!is_array($cols)) $cols = [];
    $slug = preg_replace('/[^a-zA-Z0-9_-]+/', '_', (string)$list['name']) ?: 'lista';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $slug . '.csv"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM UTF-8 para abrir com acentos no Excel
    fputcsv($out, $cols, ';');
    foreach ($items as $it) {
        $data = json_decode((string)$it['data_json'], true);
        if (!is_array($data)) $data = [];
        $row = [];
        foreach ($cols as $c) {
            $row[] = (string)($data[$c] ?? '');
        }
        fputcsv($out, $row, ';');
    }
    fclose($out);
    exit;
}

function portal_col_index_to_letters(int $idx): string {
    $s = '';
    $idx++;
    while ($idx > 0) {
        $rem = ($idx - 1) % 26;
        $s = chr(65 + $rem) . $s;
        $idx = intdiv($idx - 1, 26);
    }
    return $s;
}

function portal_export_list_xlsx(array $list, array $items): never {
    if (!class_exists('ZipArchive')) {
        portal_export_list_csv($list, $items);
    }

    $cols = json_decode((string)$list['columns_json'], true);
    if (!is_array($cols)) $cols = [];
    $slug = preg_replace('/[^a-zA-Z0-9_-]+/', '_', (string)$list['name']) ?: 'lista';

    $xmlEsc = static fn(string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $rowsXml = '';

    $buildRow = static function (int $rNum, array $cells) use ($xmlEsc): string {
        $out = '<row r="' . $rNum . '">';
        foreach ($cells as $cIdx => $val) {
            $ref = portal_col_index_to_letters($cIdx) . $rNum;
            $out .= '<c r="' . $ref . '" t="inlineStr"><is><t>' . $xmlEsc((string)$val) . '</t></is></c>';
        }
        return $out . '</row>';
    };

    $rowsXml .= $buildRow(1, $cols);
    $rNum = 2;
    foreach ($items as $it) {
        $data = json_decode((string)$it['data_json'], true);
        if (!is_array($data)) $data = [];
        $row = [];
        foreach ($cols as $c) {
            $row[] = (string)($data[$c] ?? '');
        }
        $rowsXml .= $buildRow($rNum++, $row);
    }

    $tmp = tempnam(sys_get_temp_dir(), 'ptxlsx_');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        @unlink($tmp);
        portal_export_list_csv($list, $items);
    }

    $zip->addFromString('[Content_Types].xml',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '</Types>'
    );
    $zip->addFromString('_rels/.rels',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>'
    );
    $zip->addFromString('xl/workbook.xml',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="' . $xmlEsc(mb_substr((string)$list['name'], 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets>'
        . '</workbook>'
    );
    $zip->addFromString('xl/_rels/workbook.xml.rels',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '</Relationships>'
    );
    $zip->addFromString('xl/worksheets/sheet1.xml',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetData>' . $rowsXml . '</sheetData>'
        . '</worksheet>'
    );
    $zip->close();

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $slug . '.xlsx"');
    header('Content-Length: ' . (string)filesize($tmp));
    header('Cache-Control: no-store');
    readfile($tmp);
    @unlink($tmp);
    exit;
}

/* ------------------------------------------------------------------ */
/* Workflows                                                           */
/* ------------------------------------------------------------------ */

function portal_render_template(string $tpl, array $vars): string {
    foreach ($vars as $k => $v) {
        $tpl = str_replace('{{' . $k . '}}', (string)$v, $tpl);
    }
    return $tpl;
}

function portal_execute_workflow(PDO $pdo, array $config, array $portal, array $user, array $wf, array $context = []): array {
    $pid = (int)$portal['id'];
    $cfg = json_decode((string)$wf['action_config_json'], true);
    if (!is_array($cfg)) $cfg = [];

    $vars = [
        'portal'  => (string)$portal['name'],
        'usuario' => (string)($user['name'] ?? 'Sistema'),
        'lista'   => (string)($context['lista'] ?? ''),
        'item'    => (string)($context['item'] ?? ''),
        'tarefa'  => (string)($context['tarefa'] ?? ''),
    ];

    $subject = portal_render_template((string)($cfg['subject'] ?? ('[' . $portal['name'] . '] ' . $wf['name'])), $vars);
    $bodyText = portal_render_template((string)($cfg['body'] ?? ('Workflow "' . $wf['name'] . '" executado por ' . $vars['usuario'] . '.')), $vars);

    $status = 'ok';
    $summary = '';

    try {
        switch ((string)$wf['action_type']) {
            case 'send_email_group':
                require_once __DIR__ . '/mailer.php';
                $st = $pdo->prepare('SELECT DISTINCT u.email, u.name FROM portal_members m JOIN users u ON u.id = m.user_id WHERE m.portal_id = ? AND u.active = 1');
                $st->execute([$pid]);
                $recipients = $st->fetchAll();
                $sent = 0;
                $html = mail_layout($subject, '<p>' . nl2br(html_escape($bodyText)) . '</p>', 'Portal: ' . (string)$portal['name']);
                foreach ($recipients as $r) {
                    $email = trim((string)($r['email'] ?? ''));
                    if ($email !== '' && send_app_mail($config, $email, $subject, $html)) {
                        $sent++;
                    }
                }
                $summary = "E-mail enviado para {$sent}/" . count($recipients) . " membro(s).";
                break;

            case 'send_email_custom':
                require_once __DIR__ . '/mailer.php';
                $rawEmails = preg_split('/[,;\s]+/', (string)($cfg['to'] ?? '')) ?: [];
                $sent = 0;
                $total = 0;
                $html = mail_layout($subject, '<p>' . nl2br(html_escape($bodyText)) . '</p>', 'Portal: ' . (string)$portal['name']);
                foreach ($rawEmails as $email) {
                    $email = trim($email);
                    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
                    $total++;
                    if (send_app_mail($config, $email, $subject, $html)) {
                        $sent++;
                    }
                }
                $summary = "E-mail enviado para {$sent}/{$total} destinatário(s).";
                break;

            case 'create_task':
                $title = mb_substr(trim($subject) ?: (string)$wf['name'], 0, 200);
                $pdo->prepare('INSERT INTO portal_tasks (portal_id, title, description, priority, status, created_by) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$pid, $title, $bodyText, 'media', 'pendente', (int)$user['id']]);
                $summary = "Tarefa criada: {$title}";
                break;

            case 'post_chat':
                $stCh = $pdo->prepare('SELECT id, name FROM portal_channels WHERE portal_id = ? ORDER BY id ASC LIMIT 1');
                $stCh->execute([$pid]);
                $ch = $stCh->fetch();
                if (!$ch) {
                    $status = 'error';
                    $summary = 'Nenhum canal de conversa encontrado no portal.';
                } else {
                    $msg = mb_substr($subject . ': ' . $bodyText, 0, 2000);
                    $pdo->prepare('INSERT INTO portal_messages (channel_id, user_id, display_name, message) VALUES (?, ?, ?, ?)')
                        ->execute([(int)$ch['id'], (int)$user['id'], '⚡ ' . $wf['name'], $msg]);
                    $summary = 'Mensagem publicada em #' . $ch['name'];
                }
                break;

            default:
                $status = 'error';
                $summary = 'Ação desconhecida.';
        }
    } catch (Throwable $e) {
        $status = 'error';
        $summary = mb_substr($e->getMessage(), 0, 480);
    }

    $pdo->prepare('UPDATE portal_workflows SET last_run_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([(int)$wf['id']]);
    $pdo->prepare('INSERT INTO portal_workflow_logs (workflow_id, status, summary, executed_by) VALUES (?, ?, ?, ?)')
        ->execute([(int)$wf['id'], $status, mb_substr($summary, 0, 500), (int)$user['id']]);

    return ['status' => $status, 'summary' => $summary];
}

function portal_trigger_workflows(PDO $pdo, array $config, array $portal, array $user, string $trigger, array $context = []): int {
    $pid = (int)$portal['id'];
    $listId = (int)($context['list_id'] ?? 0);
    $st = $pdo->prepare('SELECT * FROM portal_workflows WHERE portal_id = ? AND active = 1 AND trigger_type = ? ORDER BY id ASC');
    $st->execute([$pid, $trigger]);
    $count = 0;
    foreach ($st->fetchAll() as $wf) {
        $wfListId = (int)($wf['trigger_list_id'] ?? 0);
        if ($wfListId > 0 && $listId > 0 && $wfListId !== $listId) {
            continue;
        }
        portal_execute_workflow($pdo, $config, $portal, $user, $wf, $context);
        $count++;
    }
    return $count;
}

/**
 * Armazena arquivos enviados em uma tarefa na biblioteca de documentos do site
 * e vincula cada documento à tarefa em portal_task_documents.
 */
function portal_attach_files_to_task(PDO $pdo, int $pid, int $taskId, array $user, array $files): int {
    $valid = [];
    foreach ($files as $f) {
        if ((int)($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $valid[] = $f;
        }
    }
    if (!$valid) return 0;

    $stLib = $pdo->prepare('SELECT id FROM portal_libraries WHERE portal_id = ? ORDER BY id ASC LIMIT 1');
    $stLib->execute([$pid]);
    $libId = (int)$stLib->fetchColumn();
    if ($libId <= 0) {
        $pdo->prepare('INSERT INTO portal_libraries (portal_id, name, description) VALUES (?, ?, ?)')
            ->execute([$pid, 'Documentos', 'Biblioteca principal de documentos do site']);
        $libId = portal_last_id($pdo, 'portal_libraries');
    }

    $attached = 0;
    $stDoc = $pdo->prepare('INSERT INTO portal_documents (library_id, folder_id, original_name, stored_name, file_size, mime_type, uploaded_by) VALUES (?, NULL, ?, ?, ?, ?, ?)');
    $stLink = $pdo->prepare('INSERT INTO portal_task_documents (task_id, document_id) VALUES (?, ?)');
    foreach ($valid as $f) {
        [$stored, $mime, $size] = portal_store_document($pdo, $libId, $f);
        $stDoc->execute([$libId, portal_clean_name((string)$f['name'], 255) ?: 'arquivo', $stored, $size, $mime, $user['id']]);
        $docId = portal_last_id($pdo, 'portal_documents');
        $stLink->execute([$taskId, $docId]);
        $attached++;
    }
    return $attached;
}
