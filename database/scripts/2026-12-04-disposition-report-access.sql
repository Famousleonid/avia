-- Initialize once. Rerunning this file preserves edits made in System > Access.
INSERT IGNORE INTO `project_settings` (`key`, `value`, `created_at`, `updated_at`)
SELECT 'access.disposition_report', CONCAT('{"role_ids":[', COALESCE(GROUP_CONCAT(`id` ORDER BY `id`), ''), ']}'), NOW(), NOW()
FROM `roles`
WHERE `name` IN ('Admin', 'Manager');
