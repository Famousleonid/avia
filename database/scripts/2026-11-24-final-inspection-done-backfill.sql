-- AVIA: one-time Final Inspection backfill.
-- Run the matching preview query first. Re-running this file fills only remaining empty Done fields.
START TRANSACTION;

UPDATE workorders AS w
JOIN (
    SELECT m.workorder_id, m.id AS main_id, m.task_id, m.date_finish, m.ignore_row,
           ROW_NUMBER() OVER (
               PARTITION BY m.workorder_id
               ORDER BY (t.archived_at IS NOT NULL), t.sort_order, t.name, t.id, m.id DESC
           ) AS inspection_rank
    FROM mains AS m
    JOIN tasks AS t ON t.id = m.task_id
    WHERE LOWER(
        REGEXP_REPLACE(
            REGEXP_REPLACE(TRIM(t.name), '^[0-9]+[.)][[:space:]]*', ''),
            '[[:space:]]+', ' '
        )
    ) = 'final inspection'
) AS inspection ON inspection.workorder_id = w.id AND inspection.inspection_rank = 1
SET w.done_at = inspection.date_finish
WHERE w.done_at IS NULL
  AND w.deleted_at IS NULL
  AND w.is_draft = 0
  AND COALESCE(inspection.ignore_row, 0) = 0
  AND inspection.date_finish IS NOT NULL;

SELECT ROW_COUNT() AS updated_workorders;

COMMIT;
