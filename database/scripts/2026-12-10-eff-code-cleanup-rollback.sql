-- Optional rollback. Run only to undo the SQL cleanup; aborts if a cleared row was edited/deleted later.
DELIMITER $$
BEGIN NOT ATOMIC
    DECLARE restore_count, conflicts INT DEFAULT 0;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

    IF NOT (DATABASE() <=> 'mcxq8917_avia') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Select the correct AVIA database.';
    END IF;

    SET TRANSACTION ISOLATION LEVEL REPEATABLE READ;
    START TRANSACTION;
    SELECT COUNT(*) INTO restore_count FROM avia_eff_code_backup_20261210 WHERE was_cleared = 1 FOR UPDATE;
    IF restore_count <> 4246 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Expected complete backup for the reviewed cleanup.';
    END IF;

    UPDATE components c JOIN avia_eff_code_backup_20261210 b
        ON b.source_table = 'components' AND b.row_id = c.id AND b.was_cleared = 1
    SET c.eff_code = CONVERT(b.old_eff_code USING utf8mb4) WHERE c.eff_code IS NULL;
    UPDATE units u JOIN avia_eff_code_backup_20261210 b
        ON b.source_table = 'units' AND b.row_id = u.id AND b.was_cleared = 1
    SET u.eff_code = CONVERT(b.old_eff_code USING utf8mb4) WHERE u.eff_code IS NULL;
    UPDATE std_processes s JOIN avia_eff_code_backup_20261210 b
        ON b.source_table = 'std_processes' AND b.row_id = s.id AND b.was_cleared = 1
    SET s.eff_code = CONVERT(b.old_eff_code USING utf8mb4) WHERE s.eff_code IS NULL;

    SELECT COUNT(*) INTO conflicts FROM avia_eff_code_backup_20261210 b
    LEFT JOIN (
        SELECT 'components' AS source_table, id, eff_code FROM components
        UNION ALL SELECT 'units', id, eff_code FROM units
        UNION ALL SELECT 'std_processes', id, eff_code FROM std_processes
    ) c ON c.source_table = b.source_table AND c.id = b.row_id
    WHERE b.was_cleared = 1 AND (c.id IS NULL OR NOT (BINARY c.eff_code <=> b.old_eff_code));

    IF conflicts <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Original values could not all be restored; nothing was changed.';
    END IF;

    DELETE FROM workorder_std_process_items;
    COMMIT;
    SELECT 'RESTORED' AS result, restore_count AS verified_original_values;
END$$
DELIMITER ;
