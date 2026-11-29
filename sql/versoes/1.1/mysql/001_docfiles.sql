-- Arquivamento de documentos no padrão TAI_DOCFILESMANAGER (CHATGPT) - MySQL/MariaDB
-- Grupo do site e subgrupo da biblioteca em storage/docs/<grupo>/<subgrupo>/.
-- Aplicado automaticamente pela atualização de versão (web/lib/db_versions.php).
-- Depois de aplicar, rode: php web/bin/migrate_docfiles.php

ALTER TABLE portals ADD COLUMN doc_group VARCHAR(18) NULL;
ALTER TABLE portal_libraries ADD COLUMN doc_subgroup VARCHAR(160) NULL;
