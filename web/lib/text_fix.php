<?php
/**
 * Corrige texto UTF-8 "codificado duas vezes" (mojibake), por exemplo
 * "Sala ReuniÃ£o" -> "Sala Reunião". Só altera a string quando ela contém o
 * padrão típico (Ã/Â seguido de byte de continuação) e o resultado é UTF-8 válido.
 */
function utf8_fix_mojibake(string $s): string {
    if ($s === '' || !preg_match('/[\xC2\xC3][\x80-\xBF]/', $s) || !preg_match('/\xC3[\x82\x83]|\xC2[\x80-\xBF]/', $s)) {
        return $s;
    }
    for ($i = 0; $i < 2; $i++) {
        $fixed = @mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8');
        if ($fixed === false || $fixed === $s || !mb_check_encoding($fixed, 'UTF-8')) break;
        $s = $fixed;
        if (!preg_match('/\xC3[\x82\x83][\x80-\xBF]/', $s)) break;
    }
    return $s;
}

/** Aplica utf8_fix_mojibake em todas as strings (chaves e valores) de um array. */
function utf8_fix_mojibake_deep(mixed $v): mixed {
    if (is_string($v)) return utf8_fix_mojibake($v);
    if (!is_array($v)) return $v;
    $out = [];
    foreach ($v as $k => $x) $out[is_string($k) ? utf8_fix_mojibake($k) : $k] = utf8_fix_mojibake_deep($x);
    return $out;
}
