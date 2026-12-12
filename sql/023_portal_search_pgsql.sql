-- (PostgreSQL) Texto dos documentos para a busca (lib/portal_search.php cria sozinho).
CREATE TABLE IF NOT EXISTS portal_doc_text (
  document_id BIGINT NOT NULL PRIMARY KEY,
  portal_id BIGINT NOT NULL,
  version_no INT NOT NULL DEFAULT 1,
  text_norm TEXT NOT NULL,
  text_orig TEXT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'ok',
  extracted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);
