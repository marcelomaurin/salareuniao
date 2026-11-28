-- Gravações das reuniões (histórico em MP4) - MySQL
-- A tabela também é criada sozinha por web/lib/recordings.php.
CREATE TABLE IF NOT EXISTS room_recordings (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    room_id BIGINT UNSIGNED NOT NULL,
    participant_key VARCHAR(64) NOT NULL,
    display_name VARCHAR(120) NOT NULL DEFAULT '',
    status VARCHAR(20) NOT NULL DEFAULT 'recording',
    source_mime VARCHAR(100) NOT NULL DEFAULT '',
    source_name VARCHAR(255) NOT NULL DEFAULT '',
    file_name VARCHAR(255) NULL,
    file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
    duration_seconds INT UNSIGNED NOT NULL DEFAULT 0,
    chunks INT UNSIGNED NOT NULL DEFAULT 0,
    error_message VARCHAR(500) NULL,
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_chunk_at DATETIME NULL,
    ended_at DATETIME NULL,
    converted_at DATETIME NULL,
    INDEX idx_room_recordings_room (room_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
