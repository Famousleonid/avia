-- Apply to the AVIA application database.
-- Adds one locked specification to Machining (AT) in each active manual.
-- The result should say COMMITTED and show equal active and verified manual counts.
-- Revision 2: Resolve IDs and counts from table data for phpMyAdmin execution.

START TRANSACTION;

SET @avia_spec = _utf8mb4'Machining of the oversize bushing/sleeve' COLLATE utf8mb4_unicode_ci;
SET @avia_now = CURRENT_TIMESTAMP;
SET @avia_group_id = NULL;
SET @avia_process_id = NULL;

-- Serialize imports for this process group.
SELECT id INTO @avia_group_id
FROM process_names
WHERE identity_name = 'Machining'
  AND name = 'Machining (AT)'
FOR UPDATE;

SELECT COALESCE(MAX(p.id), 0) INTO @avia_last_existing_definition
FROM processes AS p
WHERE p.process_names_id = @avia_group_id
  AND TRIM(p.process) = @avia_spec;

SELECT COUNT(*), COALESCE(SUM(mp.is_locked = 1), 0)
INTO @avia_links_before, @avia_locks_before
FROM manual_processes AS mp
JOIN manuals AS m ON m.id = mp.manual_id
JOIN processes AS p ON p.id = mp.processes_id
WHERE m.deleted_at IS NULL
  AND mp.deleted_at IS NULL
  AND p.process_names_id = @avia_group_id
  AND TRIM(p.process) = @avia_spec;

-- An archived or superseded definition remains available for historical references.
-- Choose a reusable definition for new links, or create one if a link is missing.
SELECT MIN(p.id) INTO @avia_process_id
FROM processes AS p
WHERE p.process_names_id = @avia_group_id
  AND TRIM(p.process) = @avia_spec
  AND NOT EXISTS (
      SELECT 1 FROM manual_processes AS mp
      WHERE mp.processes_id = p.id AND mp.deleted_at IS NOT NULL
  )
  AND NOT EXISTS (
      SELECT 1
      FROM manual_process_versions AS v
      JOIN manual_processes AS mp ON mp.id = v.manual_process_id
      WHERE v.process_id = p.id
        AND (mp.deleted_at IS NOT NULL OR NOT (mp.processes_id <=> p.id))
  );

SELECT EXISTS (
    SELECT 1
    FROM manuals AS m
    WHERE m.deleted_at IS NULL
      AND NOT EXISTS (
          SELECT 1
          FROM manual_processes AS mp
          JOIN processes AS p ON p.id = mp.processes_id
          WHERE mp.manual_id = m.id
            AND mp.deleted_at IS NULL
            AND p.process_names_id = @avia_group_id
            AND TRIM(p.process) = @avia_spec
      )
) INTO @avia_missing_link;

INSERT INTO processes (process_names_id, process, created_at, updated_at)
SELECT @avia_group_id, @avia_spec, @avia_now, @avia_now
WHERE @avia_group_id IS NOT NULL
  AND @avia_process_id IS NULL
  AND @avia_missing_link = 1;

SELECT MIN(p.id) INTO @avia_added_definition
FROM processes AS p
WHERE p.process_names_id = @avia_group_id
  AND TRIM(p.process) = @avia_spec
  AND p.id > @avia_last_existing_definition;

SET @avia_process_id = COALESCE(@avia_process_id, @avia_added_definition);

INSERT INTO manual_processes (
    manual_id, processes_id, is_locked, locked_at, created_at, updated_at
)
SELECT m.id, @avia_process_id, 1, @avia_now, @avia_now, @avia_now
FROM manuals AS m
LEFT JOIN (
    manual_processes AS existing
    JOIN processes AS p ON p.id = existing.processes_id
        AND p.process_names_id = @avia_group_id
        AND TRIM(p.process) = @avia_spec
) ON existing.manual_id = m.id AND existing.deleted_at IS NULL
WHERE m.deleted_at IS NULL
  AND @avia_process_id IS NOT NULL
  AND existing.id IS NULL
ORDER BY m.id;

UPDATE manual_processes AS mp
JOIN manuals AS m ON m.id = mp.manual_id
JOIN processes AS p ON p.id = mp.processes_id
SET mp.is_locked = 1,
    mp.locked_by_user_id = NULL,
    mp.locked_at = @avia_now,
    mp.updated_at = @avia_now
WHERE m.deleted_at IS NULL
  AND mp.deleted_at IS NULL
  AND mp.is_locked = 0
  AND p.process_names_id = @avia_group_id
  AND TRIM(p.process) = @avia_spec;

SELECT COUNT(*),
       COALESCE(SUM(spec.link_count = 1 AND spec.lock_count = 1), 0),
       COALESCE(SUM(spec.link_count > 1), 0),
       COALESCE(SUM(spec.link_count), 0),
       COALESCE(SUM(spec.lock_count), 0)
INTO @avia_active_manuals, @avia_verified_manuals, @avia_manuals_with_duplicates,
     @avia_links_after, @avia_locks_after
FROM manuals AS m
LEFT JOIN (
    SELECT mp.manual_id, COUNT(*) AS link_count, SUM(mp.is_locked = 1) AS lock_count
    FROM manual_processes AS mp
    JOIN processes AS p ON p.id = mp.processes_id
    WHERE mp.deleted_at IS NULL
      AND p.process_names_id = @avia_group_id
      AND TRIM(p.process) = @avia_spec
    GROUP BY mp.manual_id
) AS spec ON spec.manual_id = m.id
WHERE m.deleted_at IS NULL;

SET @avia_finish_sql = IF(
    @avia_group_id IS NOT NULL
    AND @avia_active_manuals > 0
    AND @avia_verified_manuals = @avia_active_manuals,
    'COMMIT',
    'ROLLBACK'
);
PREPARE avia_finish FROM @avia_finish_sql;
EXECUTE avia_finish;
DEALLOCATE PREPARE avia_finish;

SELECT IF(@avia_finish_sql = 'COMMIT', 'COMMITTED', 'ROLLED BACK') AS result,
       @avia_active_manuals AS active_manuals,
       @avia_verified_manuals AS verified_manuals,
       @avia_manuals_with_duplicates AS manuals_with_duplicates,
       IF(@avia_finish_sql = 'COMMIT', @avia_added_definition IS NOT NULL, 0) AS definitions_added,
       CAST(IF(@avia_finish_sql = 'COMMIT', @avia_links_after - @avia_links_before, 0) AS SIGNED) AS links_added,
       CAST(IF(@avia_finish_sql = 'COMMIT',
          (@avia_locks_after - @avia_locks_before) - (@avia_links_after - @avia_links_before),
          0) AS SIGNED) AS existing_links_locked;
