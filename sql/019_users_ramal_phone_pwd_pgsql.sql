-- Ramal, Telefone e Flag de troca obrigatória de senha em users - PostgreSQL

ALTER TABLE users ADD COLUMN IF NOT EXISTS ramal VARCHAR(40) NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS telefone VARCHAR(40) NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS must_change_password SMALLINT NOT NULL DEFAULT 0;
