<?php
declare(strict_types=1);

/**
 * Identidade visual do site (Configurações → Ambiente): marca, nome do sistema e logo.
 * Os valores ficam em system_parameters (site.brand, site.product) e o logo em storage/branding/.
 */

const SITE_LOGO_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'];
const SITE_LOGO_MAX_BYTES = 1048576;

function site_branding(): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $brand = 'Maurinsoft';
    $product = 'Sala Reunião';
    if (function_exists('get_system_parameter')) {
        try {
            $brand = trim((string)get_system_parameter('site.brand', $brand)) ?: $brand;
            $product = trim((string)get_system_parameter('site.product', $product)) ?: $product;
        } catch (Throwable $e) {}
    }
    return $cache = ['brand' => $brand, 'product' => $product];
}

function site_brand(): string { return site_branding()['brand']; }
function site_product(): string { return site_branding()['product']; }
function site_name(): string { return trim(site_brand() . ' ' . site_product()); }

function site_logo_dir(): string { return __DIR__ . '/../storage/branding'; }

/** Caminho do arquivo do logo enviado, ou null se ainda não houver logo. */
function site_logo_file(): ?string
{
    foreach (SITE_LOGO_TYPES as $ext) {
        $f = site_logo_dir() . '/logo.' . $ext;
        if (is_file($f)) return $f;
    }
    return null;
}

function site_logo_url(): ?string
{
    $f = site_logo_file();
    return $f ? 'brand_logo.php?v=' . filemtime($f) : null;
}

/** Bloco do logo: imagem enviada ou a inicial da marca. */
function site_logo_html(string $style = ''): string
{
    $st = $style !== '' ? ' style="' . htmlspecialchars($style, ENT_QUOTES) . '"' : '';
    $url = site_logo_url();
    if ($url) {
        return '<div class="sr-brand-logo sr-brand-logo-img"' . $st . '><img src="' . htmlspecialchars($url, ENT_QUOTES) . '" alt="' . htmlspecialchars(site_brand(), ENT_QUOTES) . '"></div>';
    }
    $initial = mb_strtoupper(mb_substr(site_brand(), 0, 1)) ?: 'M';
    return '<div class="sr-brand-logo"' . $st . '>' . htmlspecialchars($initial, ENT_QUOTES) . '</div>';
}

/** <link> do favicon e o CSS do logo em imagem, para o <head> das páginas. */
function site_head_tags(): string
{
    $out = '<style>.sr-brand-logo-img{background:transparent!important;box-shadow:none!important;overflow:hidden;padding:0}.sr-brand-logo-img img{width:100%;height:100%;object-fit:contain;display:block}</style>';
    $url = site_logo_url();
    if ($url) $out .= '<link rel="icon" href="' . htmlspecialchars($url, ENT_QUOTES) . '">';
    return $out;
}

/** Grava o logo enviado. Retorna [ok, mensagem]. */
function site_logo_save(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return [true, ''];
    if (($file['error'] ?? 0) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) return [false, 'Falha no envio do logo.'];
    if ((int)$file['size'] > SITE_LOGO_MAX_BYTES) return [false, 'O logo deve ter no máximo 1 MB.'];
    $info = @getimagesize((string)$file['tmp_name']);
    $mime = $info['mime'] ?? '';
    if (!isset(SITE_LOGO_TYPES[$mime])) return [false, 'Use uma imagem PNG, JPG, WEBP ou GIF.'];
    $dir = site_logo_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return [false, 'Não foi possível criar a pasta storage/branding.'];
    site_logo_remove();
    if (!move_uploaded_file((string)$file['tmp_name'], $dir . '/logo.' . SITE_LOGO_TYPES[$mime])) {
        return [false, 'Não foi possível gravar o logo em storage/branding.'];
    }
    return [true, 'Logo atualizado.'];
}

function site_logo_remove(): array
{
    foreach (SITE_LOGO_TYPES as $ext) {
        $f = site_logo_dir() . '/logo.' . $ext;
        if (is_file($f)) @unlink($f);
    }
    return [true, 'Logo removido.'];
}
