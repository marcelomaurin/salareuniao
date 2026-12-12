-- Histórico de versões dos documentos do Portal (PostgreSQL).
CREATE TABLE IF NOT EXISTS portal_document_versions (
  id BIGSERIAL PRIMARY KEY,
  document_id BIGINT NOT NULL,
  portal_id BIGINT NOT NULL,
  version_no INT NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  version_file VARCHAR(255) NOT NULL,
  file_size BIGINT NOT NULL DEFAULT 0,
  mime_type VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
  uploaded_by BIGINT NULL,
  version_comment VARCHAR(255) NULL,
  created_at TIMESTAMP NULL,
  archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (document_id, version_no)
);

ALTER TABLE portal_documents ADD COLUMN IF NOT EXISTS version_no INT NOT NULL DEFAULT 1;
ALTER TABLE portal_documents ADD COLUMN IF NOT EXISTS version_comment VARCHAR(255) NULL;
