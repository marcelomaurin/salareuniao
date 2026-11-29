<?php
declare(strict_types=1);

/**
 * Versão da aplicação Sala Reunião.
 *
 * Ao lançar uma versão nova:
 *   1. troque APP_VERSION abaixo;
 *   2. crie sql/versoes/<versão>/mysql/ e sql/versoes/<versão>/pgsql/ com os
 *      arquivos .sql daquela versão (aplicados em ordem alfabética).
 * No primeiro acesso, lib/db_versions.php aplica sozinho os patches de cada
 * versão entre a do banco (parâmetro "versao" em system_parameters) e esta.
 */
const APP_VERSION = '1.1';
