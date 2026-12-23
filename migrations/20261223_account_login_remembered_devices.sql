-- Allow the new account flow to omit national ID and password.
-- Existing users' values are preserved; only the columns become nullable.
ALTER TABLE users
    MODIFY national_id VARCHAR(20) NULL DEFAULT NULL,
    MODIFY password VARCHAR(255) NULL DEFAULT NULL;

-- Store only SHA-256 hashes of long random device tokens, never the raw tokens.
CREATE TABLE IF NOT EXISTS remembered_devices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT(11) NOT NULL,
    token_hash BINARY(32) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    last_used_at DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_remembered_devices_token_hash (token_hash),
    KEY idx_remembered_devices_user_expires (user_id, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
