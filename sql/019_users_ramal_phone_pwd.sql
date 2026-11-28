-- Ramal, Telefone e Flag de troca obrigatória de senha em users - MySQL/MariaDB

ALTER TABLE users ADD COLUMN ramal VARCHAR(40) NULL;
ALTER TABLE users ADD COLUMN telefone VARCHAR(40) NULL;
ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0;
