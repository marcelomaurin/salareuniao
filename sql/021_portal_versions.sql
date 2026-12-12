-- Histórico de versões dos documentos do Portal (lib/portal_versions.php cria sozinho).
-- Arquivos das versões antigas: web/storage/portal/<site>/versoes/<documento>/
CREATE TABLE IF NOT EXISTS portal_document_versions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_id BIGINT UNSIGNED NOT NULL,
  portal_id BIGINT UNSIGNED NOT NULL,
  version_no INT NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  version_file VARCHAR(255) NOT NULL,
  file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
  mime_type VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
  uploaded_by BIGINT UNSIGNED NULL,
  version_comment VARCHAR(255) NULL,
  created_at DATETIME NULL,
  archived_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_doc_version (document_id, version_no)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE portal_documents ADD COLUMN version_no INT NOT NULL DEFAULT 1;
ALTER TABLE portal_documents ADD COLUMN version_comment VARCHAR(255) NULL;
