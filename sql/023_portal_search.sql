-- Texto dos documentos para a busca (lib/portal_search.php cria sozinho).
CREATE TABLE IF NOT EXISTS portal_doc_text (
  document_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  portal_id BIGINT UNSIGNED NOT NULL,
  version_no INT NOT NULL DEFAULT 1,
  text_norm LONGTEXT NOT NULL,
  text_orig LONGTEXT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'ok',
  extracted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
