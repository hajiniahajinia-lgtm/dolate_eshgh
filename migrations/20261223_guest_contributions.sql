-- Guest submissions: no account, no manager approval, private phone storage.
CREATE TABLE IF NOT EXISTS guest_contributions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    topic_id INT(11) NOT NULL,
    contribution_type ENUM('topic','idea') NOT NULL,
    author_name VARCHAR(100) NOT NULL,
    phone VARCHAR(20) NOT NULL,
    content TEXT NULL,
    ip_hash BINARY(32) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_guest_contributions_topic_type (topic_id, contribution_type, id),
    KEY idx_guest_contributions_ip_created (ip_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
