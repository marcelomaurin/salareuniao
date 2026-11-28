<?php
declare(strict_types=1);

// Serve o logo do site enviado em Configurações → Ambiente (não exige login: aparece no login).
require __DIR__ . '/lib/branding.php';

$f = site_logo_file();
if (!$f) {
    http_response_code(404);
    exit;
}
$ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
$types = array_flip(SITE_LOGO_TYPES);
header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=86400');
header('Content-Length: ' . filesize($f));
readfile($f);
