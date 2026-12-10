-- Run after 2026-12-04-disposition-report.sql and before deploying the XLS export.
CREATE TABLE IF NOT EXISTS `workorder_disposition_xls` (
    `workorder_id` BIGINT UNSIGNED NOT NULL,
    `revision` INT UNSIGNED NOT NULL,
    `path` VARCHAR(255) NOT NULL,
    `size` BIGINT UNSIGNED NOT NULL,
    `created_by` BIGINT UNSIGNED NULL,
    `created_at` TIMESTAMP NOT NULL,
    PRIMARY KEY (`workorder_id`, `revision`),
    CONSTRAINT `workorder_disposition_xls_workorder_id_foreign`
        FOREIGN KEY (`workorder_id`) REFERENCES `workorder_disposition_reports` (`workorder_id`) ON DELETE CASCADE,
    CONSTRAINT `workorder_disposition_xls_created_by_foreign`
        FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
