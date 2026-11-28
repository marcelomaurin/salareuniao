-- Listas (Excel), Tarefas e Workflows do Portal - PostgreSQL

CREATE TABLE IF NOT EXISTS portal_lists (
    id BIGSERIAL PRIMARY KEY,
    portal_id BIGINT NOT NULL,
    name VARCHAR(160) NOT NULL,
    description VARCHAR(255) NULL,
    columns_json TEXT NOT NULL,
    created_by BIGINT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL,
    FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS portal_list_items (
    id BIGSERIAL PRIMARY KEY,
    list_id BIGINT NOT NULL,
    data_json TEXT NOT NULL,
    created_by BIGINT NULL,
    updated_by BIGINT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL,
    FOREIGN KEY (list_id) REFERENCES portal_lists(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS portal_workflows (
    id BIGSERIAL PRIMARY KEY,
    portal_id BIGINT NOT NULL,
    name VARCHAR(160) NOT NULL,
    trigger_type VARCHAR(40) NOT NULL DEFAULT 'manual',
    trigger_list_id BIGINT NULL,
    action_type VARCHAR(40) NOT NULL DEFAULT 'send_email_group',
    action_config_json TEXT NOT NULL,
    active SMALLINT NOT NULL DEFAULT 1,
    last_run_at TIMESTAMP NULL,
    created_by BIGINT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS portal_workflow_logs (
    id BIGSERIAL PRIMARY KEY,
    workflow_id BIGINT NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'ok',
    summary VARCHAR(500) NULL,
    executed_by BIGINT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (workflow_id) REFERENCES portal_workflows(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS portal_tasks (
    id BIGSERIAL PRIMARY KEY,
    portal_id BIGINT NOT NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT NULL,
    assigned_to BIGINT NULL,
    workflow_id BIGINT NULL,
    depends_on_task_id BIGINT NULL,
    is_planned SMALLINT NOT NULL DEFAULT 1,
    priority VARCHAR(20) NOT NULL DEFAULT 'media',
    status VARCHAR(20) NOT NULL DEFAULT 'pendente',
    progress SMALLINT NOT NULL DEFAULT 0,
    start_date VARCHAR(20) NULL,
    due_date VARCHAR(20) NULL,
    estimated_hours DECIMAL(8,2) NOT NULL DEFAULT 0,
    estimated_cost DECIMAL(10,2) NOT NULL DEFAULT 0,
    created_by BIGINT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL,
    FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS portal_task_documents (
    task_id BIGINT NOT NULL,
    document_id BIGINT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (task_id, document_id),
    FOREIGN KEY (task_id) REFERENCES portal_tasks(id) ON DELETE CASCADE
);

CREATE INDEX idx_portal_lists_portal ON portal_lists (portal_id);
CREATE INDEX idx_portal_list_items_list ON portal_list_items (list_id);
CREATE INDEX idx_portal_workflows_portal ON portal_workflows (portal_id, active);
CREATE INDEX idx_portal_workflow_logs_wf ON portal_workflow_logs (workflow_id, id);
CREATE INDEX idx_portal_tasks_portal ON portal_tasks (portal_id, status);
