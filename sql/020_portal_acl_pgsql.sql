-- Permissão por biblioteca, pasta e documento do Portal (PostgreSQL).
CREATE TABLE IF NOT EXISTS portal_acl_restricted (
  object_type VARCHAR(12) NOT NULL,
  object_id BIGINT NOT NULL,
  portal_id BIGINT NOT NULL,
  restricted_by BIGINT NULL,
  restricted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (object_type, object_id)
);

CREATE TABLE IF NOT EXISTS portal_acl_grants (
  id BIGSERIAL PRIMARY KEY,
  portal_id BIGINT NOT NULL,
  object_type VARCHAR(12) NOT NULL,
  object_id BIGINT NOT NULL,
  user_id BIGINT NOT NULL,
  access VARCHAR(8) NOT NULL DEFAULT 'read',
  granted_by BIGINT NULL,
  granted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (object_type, object_id, user_id)
);
