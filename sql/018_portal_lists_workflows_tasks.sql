-- Listas (Excel), Tarefas e Workflows do Portal - MySQL/MariaDB

CREATE TABLE IF NOT EXISTS portal_lists (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    portal_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(160) NOT NULL,
    description VARCHAR(255) NULL,
    columns_json TEXT NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL,
    FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal_list_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    list_id BIGINT UNSIGNED NOT NULL,
    data_json LONGTEXT NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    updated_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL,
    FOREIGN KEY (list_id) REFERENCES portal_lists(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal_workflows (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    portal_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(160) NOT NULL,
    trigger_type VARCHAR(40) NOT NULL DEFAULT 'manual',
    trigger_list_id BIGINT UNSIGNED NULL,
    action_type VARCHAR(40) NOT NULL DEFAULT 'send_email_group',
    action_config_json TEXT NOT NULL,
    active SMALLINT NOT NULL DEFAULT 1,
    last_run_at TIMESTAMP NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal_workflow_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workflow_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'ok',
    summary VARCHAR(500) NULL,
    executed_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (workflow_id) REFERENCES portal_workflows(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal_tasks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    portal_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT NULL,
    assigned_to BIGINT UNSIGNED NULL,
    workflow_id BIGINT UNSIGNED NULL,
    depends_on_task_id BIGINT UNSIGNED NULL,
    is_planned SMALLINT NOT NULL DEFAULT 1,
    priority VARCHAR(20) NOT NULL DEFAULT 'media',
    status VARCHAR(20) NOT NULL DEFAULT 'pendente',
    progress SMALLINT NOT NULL DEFAULT 0,
    start_date VARCHAR(20) NULL,
    due_date VARCHAR(20) NULL,
    estimated_hours DECIMAL(8,2) NOT NULL DEFAULT 0,
    estimated_cost DECIMAL(10,2) NOT NULL DEFAULT 0,
    created_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL,
    FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS portal_task_documents (
    task_id BIGINT UNSIGNED NOT NULL,
    document_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (task_id, document_id),
    FOREIGN KEY (task_id) REFERENCES portal_tasks(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX idx_portal_lists_portal ON portal_lists (portal_id);
CREATE INDEX idx_portal_list_items_list ON portal_list_items (list_id);
CREATE INDEX idx_portal_workflows_portal ON portal_workflows (portal_id, active);
CREATE INDEX idx_portal_workflow_logs_wf ON portal_workflow_logs (workflow_id, id);
CREATE INDEX idx_portal_tasks_portal ON portal_tasks (portal_id, status);
