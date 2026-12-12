-- (PostgreSQL) Fluxos do Portal: fila, avisos, quem segue e aprovações (lib/portal_flows.php cria sozinho).
ALTER TABLE portal_workflows ADD COLUMN IF NOT EXISTS steps_json TEXT NULL;
ALTER TABLE portal_workflows ADD COLUMN IF NOT EXISTS trigger_config_json TEXT NULL;
ALTER TABLE portal_workflows ADD COLUMN IF NOT EXISTS next_run_at TIMESTAMP NULL;
ALTER TABLE portal_workflows ADD COLUMN IF NOT EXISTS fail_count INT NOT NULL DEFAULT 0;
ALTER TABLE portal_workflow_logs ADD COLUMN IF NOT EXISTS details TEXT NULL;
ALTER TABLE portal_workflow_logs ADD COLUMN IF NOT EXISTS trigger_type VARCHAR(40) NULL;

CREATE TABLE IF NOT EXISTS portal_flow_queue (
  id BIGSERIAL PRIMARY KEY, portal_id BIGINT NOT NULL, workflow_id BIGINT NOT NULL DEFAULT 0,
  kind VARCHAR(20) NOT NULL DEFAULT 'workflow', payload_json TEXT NOT NULL, user_id BIGINT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'pending', attempts INT NOT NULL DEFAULT 0, next_step INT NOT NULL DEFAULT 0,
  run_after TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, locked_at TIMESTAMP NULL, last_error VARCHAR(500) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, finished_at TIMESTAMP NULL
);
CREATE TABLE IF NOT EXISTS portal_flow_fired (
  workflow_id BIGINT NOT NULL, fire_key VARCHAR(120) NOT NULL, fired_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (workflow_id, fire_key)
);
CREATE TABLE IF NOT EXISTS portal_notifications (
  id BIGSERIAL PRIMARY KEY, portal_id BIGINT NOT NULL, user_id BIGINT NOT NULL,
  title VARCHAR(200) NOT NULL, body TEXT NULL, link VARCHAR(500) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, read_at TIMESTAMP NULL
);
CREATE TABLE IF NOT EXISTS portal_subscriptions (
  id BIGSERIAL PRIMARY KEY, portal_id BIGINT NOT NULL, user_id BIGINT NOT NULL,
  object_type VARCHAR(12) NOT NULL, object_id BIGINT NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (user_id, object_type, object_id)
);
CREATE TABLE IF NOT EXISTS portal_approvals (
  id BIGSERIAL PRIMARY KEY, portal_id BIGINT NOT NULL, workflow_id BIGINT NULL,
  object_type VARCHAR(12) NOT NULL DEFAULT '', object_id BIGINT NOT NULL DEFAULT 0, title VARCHAR(255) NOT NULL,
  message TEXT NULL, mode VARCHAR(10) NOT NULL DEFAULT 'primeiro', status VARCHAR(12) NOT NULL DEFAULT 'pendente',
  requested_by BIGINT NULL, due_at TIMESTAMP NULL, reminder_days INT NOT NULL DEFAULT 0, last_reminder_at TIMESTAMP NULL,
  on_expire VARCHAR(10) NOT NULL DEFAULT 'recusar', config_json TEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, completed_at TIMESTAMP NULL, result_comment TEXT NULL
);
CREATE TABLE IF NOT EXISTS portal_approval_responses (
  id BIGSERIAL PRIMARY KEY, approval_id BIGINT NOT NULL, user_id BIGINT NOT NULL,
  decision VARCHAR(12) NOT NULL DEFAULT 'pendente', comment TEXT NULL, responded_at TIMESTAMP NULL,
  UNIQUE (approval_id, user_id)
);
