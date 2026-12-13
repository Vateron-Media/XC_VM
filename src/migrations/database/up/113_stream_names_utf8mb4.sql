-- Change all columns in each FULLTEXT search index together. Keep the ASCII source hash unchanged.
-- No down migration: converting back to three-byte UTF-8 would corrupt names saved after upgrade.
ALTER TABLE `streams`
  MODIFY COLUMN `stream_display_name` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci,
  MODIFY COLUMN `stream_source` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci,
  MODIFY COLUMN `notes` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci,
  MODIFY COLUMN `channel_id` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci DEFAULT NULL;

ALTER TABLE `streams_series`
  MODIFY COLUMN `title` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci DEFAULT NULL,
  MODIFY COLUMN `plot` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci,
  MODIFY COLUMN `cast` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci,
  MODIFY COLUMN `director` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci DEFAULT NULL;

ALTER TABLE `streams_categories`
  MODIFY COLUMN `category_name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci DEFAULT NULL;

ALTER TABLE `providers_streams`
  MODIFY COLUMN `stream_display_name` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;
