-- Select the AVIA production database, then import this entire file as one script.
-- Audited on 10/Dec/2026. Exact single L/R (ignoring case/outer spaces) are kept byte-for-byte.
-- A count mismatch aborts. Original non-NULL values are retained in the named backup table.
DELIMITER $$
BEGIN NOT ATOMIC
    DECLARE saved_rows, current_parts, current_units, current_std, differences INT DEFAULT 0;
    DECLARE cache_rows INT DEFAULT 0;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

    IF NOT (DATABASE() <=> 'mcxq8917_avia') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Select the correct AVIA database.';
    END IF;

    CREATE TABLE IF NOT EXISTS avia_eff_code_backup_20261210 (
        source_table ENUM('components','units','std_processes') NOT NULL,
        row_id BIGINT UNSIGNED NOT NULL,
        old_eff_code VARBINARY(1020) NOT NULL,
        was_cleared TINYINT UNSIGNED NOT NULL,
        PRIMARY KEY (source_table, row_id)
    ) ENGINE=InnoDB;

    SET TRANSACTION ISOLATION LEVEL REPEATABLE READ;
    START TRANSACTION;
    SELECT COUNT(*) INTO saved_rows FROM avia_eff_code_backup_20261210 FOR UPDATE;
    SELECT COALESCE(SUM(eff_code IS NOT NULL AND BINARY UPPER(TRIM(eff_code)) NOT IN ('L','R')),0)
        INTO current_parts FROM components FOR UPDATE;
    SELECT COALESCE(SUM(eff_code IS NOT NULL AND BINARY UPPER(TRIM(eff_code)) NOT IN ('L','R')),0)
        INTO current_units FROM units FOR UPDATE;
    SELECT COALESCE(SUM(eff_code IS NOT NULL AND BINARY UPPER(TRIM(eff_code)) NOT IN ('L','R')),0)
        INTO current_std FROM std_processes FOR UPDATE;

    IF saved_rows > 0 AND current_parts + current_units + current_std = 0 THEN
        COMMIT;
        SELECT 'ALREADY CLEAN' AS result;
    ELSE
        IF saved_rows <> 0 OR current_parts <> 3980 OR current_units <> 60 OR current_std <> 206 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Counts or backup differ from the reviewed baseline. Run preview again.';
        END IF;

        INSERT INTO avia_eff_code_backup_20261210 (source_table, row_id, old_eff_code, was_cleared)
        SELECT 'components', id, BINARY eff_code, BINARY UPPER(TRIM(eff_code)) NOT IN ('L','R') FROM components WHERE eff_code IS NOT NULL
        UNION ALL
        SELECT 'units', id, BINARY eff_code, BINARY UPPER(TRIM(eff_code)) NOT IN ('L','R') FROM units WHERE eff_code IS NOT NULL
        UNION ALL
        SELECT 'std_processes', id, BINARY eff_code, BINARY UPPER(TRIM(eff_code)) NOT IN ('L','R') FROM std_processes WHERE eff_code IS NOT NULL;

        UPDATE components c JOIN avia_eff_code_backup_20261210 b
            ON b.source_table = 'components' AND b.row_id = c.id AND b.was_cleared = 1
        SET c.eff_code = NULL WHERE BINARY c.eff_code = b.old_eff_code;
        UPDATE units u JOIN avia_eff_code_backup_20261210 b
            ON b.source_table = 'units' AND b.row_id = u.id AND b.was_cleared = 1
        SET u.eff_code = NULL WHERE BINARY u.eff_code = b.old_eff_code;
        UPDATE std_processes s JOIN avia_eff_code_backup_20261210 b
            ON b.source_table = 'std_processes' AND b.row_id = s.id AND b.was_cleared = 1
        SET s.eff_code = NULL WHERE BINARY s.eff_code = b.old_eff_code;

        SELECT COUNT(*) INTO differences FROM avia_eff_code_backup_20261210 b
        LEFT JOIN (
            SELECT 'components' AS source_table, id, eff_code FROM components
            UNION ALL SELECT 'units', id, eff_code FROM units
            UNION ALL SELECT 'std_processes', id, eff_code FROM std_processes
        ) c ON c.source_table = b.source_table AND c.id = b.row_id
        WHERE c.id IS NULL OR NOT (BINARY c.eff_code <=> IF(b.was_cleared, NULL, b.old_eff_code));

        IF differences <> 0 OR (SELECT COUNT(*) FROM avia_eff_code_backup_20261210 WHERE was_cleared = 1) <> current_parts + current_units + current_std THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'EFF post-check failed; changes rolled back.';
        END IF;

        -- Derived cache. Rebuilding will also recover parts formerly filtered out by EFF.
        SELECT COUNT(*) INTO cache_rows FROM workorder_std_process_items FOR UPDATE;
        DELETE FROM workorder_std_process_items;

        COMMIT;
        SELECT 'COMMITTED' AS result, current_parts AS parts_cleared, current_units AS units_cleared,
            current_std AS std_cleared, cache_rows AS derived_rows_invalidated;
    END IF;
END$$
DELIMITER ;
