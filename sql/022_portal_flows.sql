-- Fluxos do Portal: fila, avisos, quem segue e aprovações (lib/portal_flows.php cria sozinho).
ALTER TABLE portal_workflows ADD COLUMN steps_json LONGTEXT NULL;
ALTER TABLE portal_workflows ADD COLUMN trigger_config_json TEXT NULL;
ALTER TABLE portal_workflows ADD COLUMN next_run_at DATETIME NULL;
ALTER TABLE portal_workflows ADD COLUMN fail_count INT NOT NULL DEFAULT 0;
ALTER TABLE portal_workflow_logs ADD COLUMN details LONGTEXT NULL;
ALTER TABLE portal_workflow_logs ADD COLUMN trigger_type VARCHAR(40) NULL;

CREATE TABLE IF NOT EXISTS portal_flow_queue (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, portal_id BIGINT UNSIGNED NOT NULL, workflow_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  kind VARCHAR(20) NOT NULL DEFAULT 'workflow', payload_json LONGTEXT NOT NULL, user_id BIGINT UNSIGNED NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'pending', attempts INT NOT NULL DEFAULT 0, next_step INT NOT NULL DEFAULT 0,
  run_after DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, locked_at DATETIME NULL, last_error VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, finished_at DATETIME NULL,
  INDEX idx_flow_queue_status (status, run_after)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS portal_flow_fired (
  workflow_id BIGINT UNSIGNED NOT NULL, fire_key VARCHAR(120) NOT NULL, fired_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (workflow_id, fire_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS portal_notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, portal_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(200) NOT NULL, body TEXT NULL, link VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, read_at DATETIME NULL,
  INDEX idx_portal_notif_user (user_id, read_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS portal_subscriptions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, portal_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL,
  object_type VARCHAR(12) NOT NULL, object_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_portal_sub (user_id, object_type, object_id), INDEX idx_portal_subs_object (object_type, object_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS portal_approvals (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, portal_id BIGINT UNSIGNED NOT NULL, workflow_id BIGINT UNSIGNED NULL,
  object_type VARCHAR(12) NOT NULL DEFAULT '', object_id BIGINT UNSIGNED NOT NULL DEFAULT 0, title VARCHAR(255) NOT NULL,
  message TEXT NULL, mode VARCHAR(10) NOT NULL DEFAULT 'primeiro', status VARCHAR(12) NOT NULL DEFAULT 'pendente',
  requested_by BIGINT UNSIGNED NULL, due_at DATETIME NULL, reminder_days INT NOT NULL DEFAULT 0, last_reminder_at DATETIME NULL,
  on_expire VARCHAR(10) NOT NULL DEFAULT 'recusar', config_json LONGTEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, completed_at DATETIME NULL, result_comment TEXT NULL,
  INDEX idx_portal_approval_status (status, due_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS portal_approval_responses (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, approval_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL,
  decision VARCHAR(12) NOT NULL DEFAULT 'pendente', comment TEXT NULL, responded_at DATETIME NULL,
  UNIQUE KEY uq_approval_user (approval_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
