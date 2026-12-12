-- Permissão por biblioteca, pasta e documento do Portal (lib/portal_acl.php cria sozinho).
-- Item restrito: deixa de herdar o acesso do site; só entram as pessoas de portal_acl_grants
-- (e os proprietários do site).
CREATE TABLE IF NOT EXISTS portal_acl_restricted (
  object_type VARCHAR(12) NOT NULL,          -- library | folder | document
  object_id BIGINT UNSIGNED NOT NULL,
  portal_id BIGINT UNSIGNED NOT NULL,
  restricted_by BIGINT UNSIGNED NULL,
  restricted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (object_type, object_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal_acl_grants (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  portal_id BIGINT UNSIGNED NOT NULL,
  object_type VARCHAR(12) NOT NULL,
  object_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  access VARCHAR(8) NOT NULL DEFAULT 'read',  -- read | edit
  granted_by BIGINT UNSIGNED NULL,
  granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_portal_acl_grant (object_type, object_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
