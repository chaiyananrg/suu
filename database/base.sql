-- Development bootstrap inferred from application queries.
-- For a fresh database only; do not run against an existing installation.
CREATE TABLE IF NOT EXISTS users (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 google_sub VARCHAR(255) NOT NULL UNIQUE,
 name VARCHAR(255) NOT NULL,
 email VARCHAR(254) NOT NULL,
 picture TEXT,
 last_login DATETIME NULL,
 INDEX(email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS certificates (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(255) NOT NULL,
 category VARCHAR(100) NOT NULL,
 shape VARCHAR(24) NOT NULL DEFAULT 'landscape',
 weight INT NOT NULL DEFAULT 80,
 image_path VARCHAR(512) NOT NULL,
 selected TINYINT(1) NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX(user_id),
 CONSTRAINT fk_cert_user FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
