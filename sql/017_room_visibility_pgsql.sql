-- Migration 017: salas públicas e privadas (PostgreSQL)
-- public: qualquer pessoa com o link entra direto; private: visível, entrada só por convite
ALTER TABLE rooms ADD COLUMN IF NOT EXISTS visibility VARCHAR(20) NOT NULL DEFAULT 'private';
