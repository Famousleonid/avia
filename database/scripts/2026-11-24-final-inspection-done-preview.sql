-- AVIA: list the workorders that would receive Done from Final Inspection.
-- Run before the backfill and again after it. An empty result means there are no candidates.
-- Prefer a current task row, even when its Finish is empty or the row is ignored.
SELECT w.number AS wo_number, w.id AS workorder_id, inspection.task_id,
       inspection.main_id, inspection.date_finish AS proposed_done
FROM workorders AS w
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
WHERE w.done_at IS NULL
  AND w.deleted_at IS NULL
  AND w.is_draft = 0
  AND COALESCE(inspection.ignore_row, 0) = 0
  AND inspection.date_finish IS NOT NULL
ORDER BY w.number, w.id;
