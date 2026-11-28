-- Portal: sites de trabalho (modelo SharePoint) - PostgreSQL
-- Gerado a partir de web/lib/portal.php (portal_schema_sql). As páginas do portal também criam estas tabelas sozinhas.

CREATE TABLE IF NOT EXISTS portals (
    id BIGSERIAL PRIMARY KEY,
    slug VARCHAR(80) NOT NULL UNIQUE,
    name VARCHAR(160) NOT NULL,
    description TEXT NULL,
    owner_user_id BIGINT NOT NULL,
    visibility VARCHAR(20) NOT NULL DEFAULT 'private',
    color VARCHAR(20) NOT NULL DEFAULT '#00d2ff',
    home_blocks VARCHAR(255) NOT NULL DEFAULT 'news,docs,rooms,chat,links',
    quick_links TEXT NULL,
    active SMALLINT NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL
);

CREATE TABLE IF NOT EXISTS portal_members (
    id BIGSERIAL PRIMARY KEY,
    portal_id BIGINT NOT NULL,
    user_id BIGINT NOT NULL,
    role VARCHAR(20) NOT NULL DEFAULT 'member',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (portal_id, user_id),
    FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS portal_libraries (
    id BIGSERIAL PRIMARY KEY,
    portal_id BIGINT NOT NULL,
    name VARCHAR(160) NOT NULL,
    description VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS portal_folders (
    id BIGSERIAL PRIMARY KEY,
    library_id BIGINT NOT NULL,
    parent_id BIGINT NULL,
    name VARCHAR(160) NOT NULL,
    created_by BIGINT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (library_id) REFERENCES portal_libraries(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS portal_documents (
    id BIGSERIAL PRIMARY KEY,
    library_id BIGINT NOT NULL,
    folder_id BIGINT NULL,
    original_name VARCHAR(255) NOT NULL,
    stored_name VARCHAR(255) NOT NULL,
    file_size BIGINT NOT NULL DEFAULT 0,
    mime_type VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
    uploaded_by BIGINT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL,
    FOREIGN KEY (library_id) REFERENCES portal_libraries(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS portal_news (
    id BIGSERIAL PRIMARY KEY,
    portal_id BIGINT NOT NULL,
    title VARCHAR(200) NOT NULL,
    body TEXT NOT NULL,
    cover_stored_name VARCHAR(255) NULL,
    cover_mime VARCHAR(120) NULL,
    author_id BIGINT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL,
    FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS portal_channels (
    id BIGSERIAL PRIMARY KEY,
    portal_id BIGINT NOT NULL,
    name VARCHAR(80) NOT NULL,
    description VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS portal_messages (
    id BIGSERIAL PRIMARY KEY,
    channel_id BIGINT NOT NULL,
    user_id BIGINT NULL,
    display_name VARCHAR(120) NOT NULL,
    message TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (channel_id) REFERENCES portal_channels(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS portal_rooms (
    portal_id BIGINT NOT NULL,
    room_id BIGINT NOT NULL,
    linked_by BIGINT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (portal_id, room_id),
    FOREIGN KEY (portal_id) REFERENCES portals(id) ON DELETE CASCADE
);

CREATE INDEX idx_portal_members_user ON portal_members (user_id);
CREATE INDEX idx_portal_libraries_portal ON portal_libraries (portal_id);
CREATE INDEX idx_portal_folders_lib ON portal_folders (library_id, parent_id);
CREATE INDEX idx_portal_docs_folder ON portal_documents (library_id, folder_id);
CREATE INDEX idx_portal_news_portal ON portal_news (portal_id, created_at);
CREATE INDEX idx_portal_channels_portal ON portal_channels (portal_id);
CREATE INDEX idx_portal_messages_channel ON portal_messages (channel_id, id);
CREATE INDEX idx_portal_rooms_room ON portal_rooms (room_id);
