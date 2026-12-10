-- Apply before copying the Disposition Report application files.
CREATE TABLE IF NOT EXISTS `workorder_disposition_reports` (
    `workorder_id` BIGINT UNSIGNED NOT NULL,
    `revision` INT UNSIGNED NOT NULL,
    `draft` JSON NOT NULL,
    `updated_by` BIGINT UNSIGNED NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`workorder_id`),
    CONSTRAINT `workorder_disposition_reports_workorder_id_foreign`
        FOREIGN KEY (`workorder_id`) REFERENCES `workorders` (`id`) ON DELETE CASCADE,
    CONSTRAINT `workorder_disposition_reports_updated_by_foreign`
        FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `workorder_disposition_pdfs` (
    `workorder_id` BIGINT UNSIGNED NOT NULL,
    `revision` INT UNSIGNED NOT NULL,
    `path` VARCHAR(255) NOT NULL,
    `size` BIGINT UNSIGNED NOT NULL,
    `created_by` BIGINT UNSIGNED NULL,
    `created_at` TIMESTAMP NOT NULL,
    PRIMARY KEY (`workorder_id`, `revision`),
    CONSTRAINT `workorder_disposition_pdfs_workorder_id_foreign`
        FOREIGN KEY (`workorder_id`) REFERENCES `workorder_disposition_reports` (`workorder_id`) ON DELETE CASCADE,
    CONSTRAINT `workorder_disposition_pdfs_created_by_foreign`
        FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
