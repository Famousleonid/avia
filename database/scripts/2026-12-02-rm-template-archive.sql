-- Run once before deploying the R&M archive code. Safe to run again.
-- Only adds a nullable archive timestamp; no templates or WO links are changed.
USE `mcxq8917_avia`;
SET @rm_archive_ddl = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rm_reports' AND COLUMN_NAME = 'archived_at'),
    'SELECT ''R&M archive column already exists'' AS result',
    'ALTER TABLE rm_reports ADD COLUMN archived_at TIMESTAMP NULL DEFAULT NULL'
);
PREPARE rm_archive_stmt FROM @rm_archive_ddl;
EXECUTE rm_archive_stmt;
DEALLOCATE PREPARE rm_archive_stmt;
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rm_reports' AND COLUMN_NAME = 'archived_at';
