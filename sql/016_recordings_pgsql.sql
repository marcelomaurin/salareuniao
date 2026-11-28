-- Gravações das reuniões (histórico em MP4) - PostgreSQL
-- A tabela também é criada sozinha por web/lib/recordings.php.
CREATE TABLE IF NOT EXISTS room_recordings (
    id BIGSERIAL PRIMARY KEY,
    room_id BIGINT NOT NULL,
    participant_key VARCHAR(64) NOT NULL,
    display_name VARCHAR(120) NOT NULL DEFAULT '',
    status VARCHAR(20) NOT NULL DEFAULT 'recording',
    source_mime VARCHAR(100) NOT NULL DEFAULT '',
    source_name VARCHAR(255) NOT NULL DEFAULT '',
    file_name VARCHAR(255) NULL,
    file_size BIGINT NOT NULL DEFAULT 0,
    duration_seconds INT NOT NULL DEFAULT 0,
    chunks INT NOT NULL DEFAULT 0,
    error_message VARCHAR(500) NULL,
    started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_chunk_at TIMESTAMP NULL,
    ended_at TIMESTAMP NULL,
    converted_at TIMESTAMP NULL
);
CREATE INDEX IF NOT EXISTS idx_room_recordings_room ON room_recordings (room_id, id);
