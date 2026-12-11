-- 0.1.0: first schema. Same statements as install.mysql.sql, so an upgrade from an earlier build without tables gets them too.
CREATE TABLE IF NOT EXISTS `#__layoutsync_events` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `kind` varchar(20) NOT NULL,
  `item` varchar(191) NOT NULL,
  `name` varchar(255) NOT NULL DEFAULT '',
  `action` varchar(20) NOT NULL,
  `author_id` int unsigned NOT NULL DEFAULT 0,
  `tab` varchar(64) DEFAULT NULL,
  `created_at` bigint unsigned NOT NULL,
  `before_hash` char(64) DEFAULT NULL,
  `after_hash` char(64) DEFAULT NULL,
  `group_id` varchar(32) NOT NULL,
  `label` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_kind_item` (`kind`, `item`, `id`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_before_hash` (`before_hash`),
  KEY `idx_after_hash` (`after_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__layoutsync_blobs` (
  `hash` char(64) NOT NULL,
  `data` longblob NOT NULL,
  `size` int unsigned NOT NULL,
  PRIMARY KEY (`hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__layoutsync_state` (
  `name` varchar(100) NOT NULL,
  `value` mediumtext NOT NULL,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
