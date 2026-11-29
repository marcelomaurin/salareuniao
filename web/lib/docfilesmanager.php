<?php
declare(strict_types=1);

/**
 * DocFilesManager — réplica em PHP do componente TAI_DOCFILESMANAGER do CHATGPT
 * (marcelomaurin/CHATGPT, pacote "AI Files", ai_docfilesmanager.pas).
 *
 * Mesmo padrão de armazenamento, para que a mesma pasta possa ser aberta pelo
 * componente em Lazarus:
 *
 *   StoragePath/
 *     docfilesmanager.json          índice (versão 1.0)
 *     <Grupo>/<SubGrupo>/<arquivo>  nome real do arquivo
 *
 * Índice, idêntico ao gravado pelo componente:
 *   {"version":"1.0","storage_path":"...","last_group_id":N,"last_subgroup_id":N,
 *    "groups":[{"id":1,"name":"G","path":"G"}],
 *    "subgroups":[{"id":1,"group_id":1,"name":"S","path":"G/S"}]}
 *
 * Regras copiadas do componente:
 *   - nome de grupo: até MaxGroupNameLength (18) caracteres;
 *   - nomes e arquivos sem \ / : * ? " < > | e sem "..";
 *   - comparação de nomes sem diferenciar maiúsculas (SameText);
 *   - não sobrescreve arquivo, a menos que AllowOverwrite seja true;
 *   - caminho final sempre dentro do StoragePath;
 *   - Initialize() sincroniza as pastas existentes no disco com o índice.
 *
 * Diferenças intencionais (não quebram a compatibilidade do índice):
 *   - grupos e subgrupos são procurados pelo id, nunca pela posição na lista
 *     (o componente usa a posição id-1 em UploadSubGrupo/GetDocument/
 *     GetFullDocument, o que falha depois que um subgrupo é apagado);
 *   - o caminho é gravado com "/" (o componente aceita "/" e "\");
 *   - o índice é gravado com trava de arquivo e troca atômica, porque o PHP
 *     atende várias requisições ao mesmo tempo;
 *   - além das regras do componente, recusa nome começando com "." (impede
 *     enviar .htaccess), caracteres de controle e nomes reservados do Windows.
 */
final class DocFilesManager
{
    public const MANIFEST = 'docfilesmanager.json';
    private const LOCK = '.docfilesmanager.lock';
    private const INVALID = ['\\', '/', ':', '*', '?', '"', '<', '>', '|'];

    public string $storagePath;
    /** @var string[] grupos criados no Initialize(), como a propriedade Groups */
    public array $groups = [];
    public bool $autoCreateDirs = true;
    public bool $allowOverwrite = false;
    public int $maxGroupNameLength = 18;

    private bool $active = false;
    private string $lastError = '';
    private int $lastGroupId = 0;
    private int $lastSubGroupId = 0;
    /** @var array<int, array{id:int,name:string,path:string}> */
    private array $groupsData = [];
    /** @var array<int, array{id:int,group_id:int,name:string,path:string}> */
    private array $subGroupsData = [];
    /** @var resource|null */
    private $lockFp = null;

    public function __construct(string $storagePath)
    {
        $this->storagePath = rtrim($storagePath, '/\\');
    }

    public function __destruct()
    {
        $this->unlock();
    }

    public function isActive(): bool { return $this->active; }
    public function lastError(): string { return $this->lastError; }

    /* ------------------------------------------------------------------ */
    /* Inicialização                                                       */
    /* ------------------------------------------------------------------ */

    public function initialize(): bool
    {
        $this->active = false;
        $this->lastError = '';
        if ($this->storagePath === '') return $this->fail('StoragePath is not configured');
        if (!is_dir($this->storagePath)) {
            if (!$this->autoCreateDirs) return $this->fail('Base directory does not exist and AutoCreateDirs is False');
            if (!@mkdir($this->storagePath, 0775, true) && !is_dir($this->storagePath)) {
                return $this->fail('Could not create base directory: ' . $this->storagePath);
            }
        }
        if (!is_writable($this->storagePath)) return $this->fail('No write permission to StoragePath');

        return $this->locked(function (): bool {
            if (!$this->loadManifest()) return false;
            $this->syncFromPhysicalFolders();
            foreach ($this->groups as $g) {
                $g = trim((string)$g);
                if ($g !== '' && !$this->grupoExists($g) && $this->addGrupoUnlocked($g) < 0) return false;
            }
            if (!$this->saveManifest()) return false;
            $this->active = true;
            return true;
        });
    }

    /* ------------------------------------------------------------------ */
    /* Grupos                                                              */
    /* ------------------------------------------------------------------ */

    public function addGrupo(string $nome): int
    {
        $this->lastError = '';
        return $this->locked(fn() => $this->reload() ? $this->addGrupoUnlocked($nome) : -1);
    }

    /** @param string|int $grupo nome ou id */
    public function delGrupo(string|int $grupo, bool $force = false): bool
    {
        $this->lastError = '';
        return $this->locked(function () use ($grupo, $force): bool {
            if (!$this->reload()) return false;
            $g = $this->findGroup($grupo);
            if (!$g) return $this->fail('Group ' . $grupo . ' not found');
            $dir = $this->combine([$g['path']]);
            if (is_dir($dir) && !$this->deleteDirectorySafe($dir, $force)) {
                return $this->fail('Failed to remove group directory: ' . $dir . ' (ensure it is empty or force is True)');
            }
            $this->subGroupsData = array_values(array_filter($this->subGroupsData, fn($s) => $s['group_id'] !== $g['id']));
            $this->groupsData = array_values(array_filter($this->groupsData, fn($x) => $x['id'] !== $g['id']));
            return $this->saveManifest();
        });
    }

    /** @return string[] */
    public function listGrupos(): array
    {
        return array_map(fn($g) => $g['name'], $this->groupsData);
    }

    public function grupoExists(string|int $grupo): bool { return $this->findGroup($grupo) !== null; }

    public function getGrupoPath(string|int $grupo): string
    {
        $g = $this->findGroup($grupo);
        return $g ? $this->combine([$g['path']]) : '';
    }

    public function getGrupoNameById(int $id): string { return $this->findGroup($id)['name'] ?? ''; }
    public function getGrupoIdByName(string $nome): int { return $this->findGroup($nome)['id'] ?? -1; }

    /* ------------------------------------------------------------------ */
    /* Subgrupos                                                           */
    /* ------------------------------------------------------------------ */

    public function addSubGrupo(string|int $grupo, string $subGrupo): int
    {
        $this->lastError = '';
        return $this->locked(function () use ($grupo, $subGrupo): int {
            if (!$this->reload()) return -1;
            if (!$this->validateName($subGrupo)) { $this->fail('Invalid subgroup name: ' . $subGrupo); return -1; }
            $g = $this->findGroup($grupo);
            if (!$g) { $this->fail('Parent Group ' . $grupo . ' does not exist'); return -1; }
            if ($this->findSub($g, $subGrupo)) { $this->fail('Subgroup already exists in this group'); return -1; }
            $dir = $this->combine([$g['path'], $subGrupo]);
            if ($this->autoCreateDirs && !is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                $this->fail('Failed to create subgroup directory: ' . $dir);
                return -1;
            }
            $id = ++$this->lastSubGroupId;
            $this->subGroupsData[] = ['id' => $id, 'group_id' => $g['id'], 'name' => $subGrupo, 'path' => $g['path'] . '/' . $subGrupo];
            return $this->saveManifest() ? $id : -1;
        });
    }

    public function delSubGrupo(string|int $grupo, string|int $subGrupo, bool $force = false): bool
    {
        $this->lastError = '';
        return $this->locked(function () use ($grupo, $subGrupo, $force): bool {
            if (!$this->reload()) return false;
            $s = $this->findSub($this->findGroup($grupo), $subGrupo);
            if (!$s) return $this->fail('Subgroup not found');
            $dir = $this->combine([$s['path']]);
            if (is_dir($dir) && !$this->deleteDirectorySafe($dir, $force)) {
                return $this->fail('Failed to remove subgroup directory: ' . $dir . ' (ensure it is empty or force is True)');
            }
            $this->subGroupsData = array_values(array_filter($this->subGroupsData, fn($x) => $x['id'] !== $s['id']));
            return $this->saveManifest();
        });
    }

    /** @return string[] */
    public function listSubGrupo(string|int $grupo): array
    {
        $g = $this->findGroup($grupo);
        if (!$g) return [];
        return array_values(array_map(fn($s) => $s['name'],
            array_filter($this->subGroupsData, fn($s) => $s['group_id'] === $g['id'])));
    }

    public function subGrupoExists(string|int $grupo, string|int $subGrupo): bool
    {
        return $this->findSub($this->findGroup($grupo), $subGrupo) !== null;
    }

    public function getSubGrupoPath(string|int $grupo, string|int $subGrupo): string
    {
        $s = $this->findSub($this->findGroup($grupo), $subGrupo);
        return $s ? $this->combine([$s['path']]) : '';
    }

    public function getSubGrupoNameById(int $id): string
    {
        foreach ($this->subGroupsData as $s) if ($s['id'] === $id) return $s['name'];
        return '';
    }

    public function getSubGrupoIdByName(string $grupo, string $subGrupo): int
    {
        return $this->findSub($this->findGroup($grupo), $subGrupo)['id'] ?? -1;
    }

    /* ------------------------------------------------------------------ */
    /* Arquivos                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Copia (ou, com $move, move) $sourceFile para o subgrupo com o nome $newFileName
     * (o nome do próprio arquivo de origem quando vazio). $move aceita arquivo
     * recebido por upload (usa move_uploaded_file).
     */
    public function uploadSubGrupo(string|int $grupo, string|int $subGrupo, string $sourceFile, string $newFileName = '', bool $move = false): bool
    {
        $this->lastError = '';
        if (!$this->active) return $this->fail('Component is not active');
        if (!is_file($sourceFile)) return $this->fail('Source file does not exist: ' . $sourceFile);
        if ($newFileName === '') $newFileName = basename($sourceFile);
        if (!$this->validateFileName($newFileName)) return $this->fail('Invalid destination filename: ' . $newFileName);
        $s = $this->findSub($this->findGroup($grupo), $subGrupo);
        if (!$s) return $this->fail('Subgroup "' . $subGrupo . '" in Group "' . $grupo . '" does not exist');
        $dest = $this->combine([$s['path'], $newFileName]);
        if (!$this->isPathInsideStorage($dest)) return $this->fail('Security Violation: Destination path is outside the storage directory.');
        $dir = dirname($dest);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return $this->fail('Failed to create subgroup directory: ' . $dir);
        if (file_exists($dest) && !$this->allowOverwrite) return $this->fail('File already exists and AllowOverwrite is False: ' . $newFileName);
        if ($move) {
            $ok = is_uploaded_file($sourceFile) ? @move_uploaded_file($sourceFile, $dest) : @rename($sourceFile, $dest);
        } else {
            $ok = @copy($sourceFile, $dest);
        }
        if (!$ok) return $this->fail('Failed to copy file from "' . $sourceFile . '" to "' . $dest . '"');
        @chmod($dest, 0664);
        return true;
    }

    /** Copia um arquivo do subgrupo para $destFile. */
    public function loadSubGrupo(string|int $grupo, string|int $subGrupo, string $fileName, string $destFile): bool
    {
        $src = $this->getFullDocument($grupo, $subGrupo, $fileName);
        if ($src === '') return false;
        if (!@copy($src, $destFile)) return $this->fail('Failed to copy file to "' . $destFile . '"');
        return true;
    }

    /** @return string[] nomes dos arquivos do subgrupo */
    public function getFilesSubGrupo(string|int $grupo, string|int $subGrupo): array
    {
        $dir = $this->getSubGrupoPath($grupo, $subGrupo);
        if ($dir === '' || !is_dir($dir)) return [];
        $out = [];
        foreach (scandir($dir) ?: [] as $n) {
            if ($n !== '.' && $n !== '..' && is_file($dir . '/' . $n)) $out[] = $n;
        }
        return $out;
    }

    public function delFileSubGrupo(string|int $grupo, string|int $subGrupo, string $fileName): bool
    {
        $path = $this->getFullDocument($grupo, $subGrupo, $fileName);
        if ($path === '') return false;
        if (!@unlink($path)) return $this->fail('Failed to delete file: ' . $fileName);
        return true;
    }

    /** Nome do arquivo quando ele existe no subgrupo; '' caso contrário. */
    public function getDocument(string|int $grupo, string|int $subGrupo, string $fileName): string
    {
        return $this->getFullDocument($grupo, $subGrupo, $fileName) !== '' ? $fileName : '';
    }

    /** Caminho completo do arquivo quando ele existe no subgrupo; '' caso contrário. */
    public function getFullDocument(string|int $grupo, string|int $subGrupo, string $fileName): string
    {
        $this->lastError = '';
        if (!$this->active) { $this->fail('Component is not active'); return ''; }
        $s = $this->findSub($this->findGroup($grupo), $subGrupo);
        if (!$s) { $this->fail('Subgroup does not exist'); return ''; }
        if (!$this->validateFileName($fileName)) { $this->fail('Invalid filename'); return ''; }
        $path = $this->combine([$s['path'], $fileName]);
        if (!$this->isPathInsideStorage($path)) { $this->fail('Security Violation: File path is outside the storage directory.'); return ''; }
        if (!is_file($path)) { $this->fail('File not found: ' . $fileName); return ''; }
        return $path;
    }

    /* ------------------------------------------------------------------ */
    /* Validação de nomes (públicas para o site sanear antes de gravar)    */
    /* ------------------------------------------------------------------ */

    public function validateName(string $name, int $maxLen = 0): bool
    {
        if (!$this->validateCommon($name)) return false;
        return !($maxLen > 0 && mb_strlen($name) > $maxLen);
    }

    public function validateFileName(string $name): bool
    {
        return $this->validateCommon($name) && mb_strlen($name) <= 200;
    }

    private function validateCommon(string $name): bool
    {
        if (trim($name) === '' || str_contains($name, '..')) return false;
        foreach (self::INVALID as $c) if (str_contains($name, $c)) return false;
        if (preg_match('/[\x00-\x1F\x7F]/', $name)) return false;
        if ($name[0] === '.' || preg_match('/[ .]$/', $name)) return false;
        if (preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(\..*)?$/i', $name)) return false;
        return mb_check_encoding($name, 'UTF-8');
    }

    /**
     * Transforma um nome qualquer num nome aceito por validateName/validateFileName.
     * $maxLen = 0 sem limite; para arquivo, a extensão é preservada ao cortar.
     */
    public static function sanitizeName(string $name, int $maxLen = 0, string $fallback = 'arquivo'): string
    {
        if (!mb_check_encoding($name, 'UTF-8')) $name = mb_convert_encoding($name, 'UTF-8', 'ISO-8859-1');
        $name = str_replace(self::INVALID, '_', $name);
        $name = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name);
        $name = (string)preg_replace('/\.{2,}/', '.', $name);
        $name = trim((string)preg_replace('/\s+/u', ' ', $name));
        $name = ltrim($name, '.');
        $name = rtrim($name, ' .');
        if ($maxLen > 0 && mb_strlen($name) > $maxLen) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $ext = ($ext !== '' && mb_strlen($ext) <= 10 && mb_strlen($ext) < $maxLen - 1) ? '.' . $ext : '';
            $name = rtrim(mb_substr(mb_substr($name, 0, mb_strlen($name) - mb_strlen($ext)), 0, $maxLen - mb_strlen($ext)), ' .') . $ext;
        }
        if ($name === '' || preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(\..*)?$/i', $name)) {
            $name = $fallback . ($name !== '' ? '_' . $name : '');
        }
        return $name;
    }

    /** Nome livre no subgrupo: "arquivo.pdf", "arquivo (2).pdf", "arquivo (3).pdf"... */
    public function uniqueFileName(string|int $grupo, string|int $subGrupo, string $fileName): string
    {
        $dir = $this->getSubGrupoPath($grupo, $subGrupo);
        if ($dir === '' || !file_exists($dir . '/' . $fileName)) return $fileName;
        $ext = pathinfo($fileName, PATHINFO_EXTENSION);
        $base = $ext !== '' ? mb_substr($fileName, 0, mb_strlen($fileName) - mb_strlen($ext) - 1) : $fileName;
        for ($i = 2; $i < 10000; $i++) {
            $cand = $base . ' (' . $i . ')' . ($ext !== '' ? '.' . $ext : '');
            if (!file_exists($dir . '/' . $cand)) return $cand;
        }
        return $base . ' (' . bin2hex(random_bytes(4)) . ')' . ($ext !== '' ? '.' . $ext : '');
    }

    /* ------------------------------------------------------------------ */
    /* Internos                                                            */
    /* ------------------------------------------------------------------ */

    private function addGrupoUnlocked(string $nome): int
    {
        if (!$this->validateName($nome, $this->maxGroupNameLength)) {
            $this->fail('Invalid group name: "' . $nome . '". Max length: ' . $this->maxGroupNameLength . ' chars.');
            return -1;
        }
        if ($this->findGroup($nome)) { $this->fail('Group already exists: ' . $nome); return -1; }
        $dir = $this->combine([$nome]);
        if ($this->autoCreateDirs && !is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->fail('Failed to create group directory: ' . $dir);
            return -1;
        }
        $id = ++$this->lastGroupId;
        $this->groupsData[] = ['id' => $id, 'name' => $nome, 'path' => $nome];
        return $this->saveManifest() ? $id : -1;
    }

    private function findGroup(string|int|null $g): ?array
    {
        if ($g === null) return null;
        foreach ($this->groupsData as $x) {
            if (is_int($g) ? $x['id'] === $g : strcasecmp($x['name'], $g) === 0) return $x;
        }
        return null;
    }

    private function findSub(?array $g, string|int $s): ?array
    {
        if (!$g) return null;
        foreach ($this->subGroupsData as $x) {
            if ($x['group_id'] !== $g['id']) continue;
            if (is_int($s) ? $x['id'] === $s : strcasecmp($x['name'], $s) === 0) return $x;
        }
        return null;
    }

    private function combine(array $parts): string
    {
        $out = $this->storagePath;
        foreach ($parts as $p) {
            $p = str_replace('\\', '/', (string)$p);
            if ($p === '') continue;
            foreach (explode('/', $p) as $seg) {
                if ($seg === '..') throw new RuntimeException('Path traversal attempt detected');
            }
            $out .= '/' . $p;
        }
        return $out;
    }

    private function isPathInsideStorage(string $path): bool
    {
        $base = realpath($this->storagePath);
        if ($base === false) return false;
        $dir = realpath(dirname($path));
        if ($dir === false) {
            // pasta ainda não existe: confere pelo texto (combine() já recusa "..")
            return str_starts_with(str_replace('\\', '/', $path), $this->storagePath . '/');
        }
        return $dir === $base || str_starts_with($dir . '/', $base . '/');
    }

    private function deleteDirectorySafe(string $dir, bool $force): bool
    {
        if (!$this->isPathInsideStorage($dir . '/x')) return false;
        foreach (scandir($dir) ?: [] as $n) {
            if ($n === '.' || $n === '..') continue;
            if (!$force) return false;
            $p = $dir . '/' . $n;
            if (is_dir($p) && !is_link($p)) {
                if (!$this->deleteDirectorySafe($p, true)) return false;
            } elseif (!@unlink($p)) {
                return false;
            }
        }
        return @rmdir($dir);
    }

    private function reload(): bool
    {
        return $this->loadManifest();
    }

    private function loadManifest(): bool
    {
        $this->groupsData = [];
        $this->subGroupsData = [];
        $this->lastGroupId = 0;
        $this->lastSubGroupId = 0;
        $file = $this->combine([self::MANIFEST]);
        if (!is_file($file)) return true;
        $raw = @file_get_contents($file);
        if ($raw === false) return $this->fail('Failed to read manifest file');
        if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
        if (trim($raw) === '') return true;
        $j = json_decode($raw, true);
        if (!is_array($j) || array_is_list($j)) return $this->fail('Manifest JSON format is not a root object');
        $this->lastGroupId = (int)($j['last_group_id'] ?? 0);
        $this->lastSubGroupId = (int)($j['last_subgroup_id'] ?? 0);
        foreach ((array)($j['groups'] ?? []) as $g) {
            if (!is_array($g)) continue;
            $this->groupsData[] = ['id' => (int)($g['id'] ?? 0), 'name' => (string)($g['name'] ?? ''), 'path' => str_replace('\\', '/', (string)($g['path'] ?? ''))];
        }
        foreach ((array)($j['subgroups'] ?? []) as $s) {
            if (!is_array($s)) continue;
            $this->subGroupsData[] = ['id' => (int)($s['id'] ?? 0), 'group_id' => (int)($s['group_id'] ?? 0),
                'name' => (string)($s['name'] ?? ''), 'path' => str_replace('\\', '/', (string)($s['path'] ?? ''))];
        }
        return true;
    }

    private function saveManifest(): bool
    {
        $data = [
            'version' => '1.0',
            'storage_path' => $this->storagePath,
            'last_group_id' => $this->lastGroupId,
            'last_subgroup_id' => $this->lastSubGroupId,
            'groups' => $this->groupsData,
            'subgroups' => $this->subGroupsData,
        ];
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $file = $this->combine([self::MANIFEST]);
        $tmp = $file . '.tmp' . bin2hex(random_bytes(4));
        if ($json === false || @file_put_contents($tmp, $json . "\n") === false || !@rename($tmp, $file)) {
            @unlink($tmp);
            return $this->fail('Failed to save manifest file');
        }
        return true;
    }

    /** Mesma regra do componente: pastas do disco que não estão no índice entram nele. */
    private function syncFromPhysicalFolders(): void
    {
        foreach (scandir($this->storagePath) ?: [] as $gName) {
            $gDir = $this->storagePath . '/' . $gName;
            if ($gName === '.' || $gName === '..' || !is_dir($gDir) || !$this->validateName($gName, $this->maxGroupNameLength)) continue;
            $g = $this->findGroup($gName);
            if (!$g) {
                $g = ['id' => ++$this->lastGroupId, 'name' => $gName, 'path' => $gName];
                $this->groupsData[] = $g;
            }
            foreach (scandir($gDir) ?: [] as $sName) {
                if ($sName === '.' || $sName === '..' || !is_dir($gDir . '/' . $sName) || !$this->validateName($sName)) continue;
                if (!$this->findSub($g, $sName)) {
                    $this->subGroupsData[] = ['id' => ++$this->lastSubGroupId, 'group_id' => $g['id'], 'name' => $sName, 'path' => $g['path'] . '/' . $sName];
                }
            }
        }
    }

    /** Executa $fn com trava exclusiva do índice (várias requisições PHP ao mesmo tempo). */
    private function locked(callable $fn): mixed
    {
        $own = $this->lockFp === null;
        if ($own) {
            $fp = @fopen($this->storagePath . '/' . self::LOCK, 'c');
            if ($fp && flock($fp, LOCK_EX)) $this->lockFp = $fp;
        }
        try {
            return $fn();
        } finally {
            if ($own) $this->unlock();
        }
    }

    private function unlock(): void
    {
        if ($this->lockFp) {
            flock($this->lockFp, LOCK_UN);
            fclose($this->lockFp);
            $this->lockFp = null;
        }
    }

    private function fail(string $msg): bool
    {
        $this->lastError = $msg;
        return false;
    }
}
