-- Run after COMMITTED. All columns named mismatches or remaining_other_codes should be zero.
WITH live AS (
    SELECT 'components' AS source_table, id, eff_code FROM components
    UNION ALL SELECT 'units', id, eff_code FROM units
    UNION ALL SELECT 'std_processes', id, eff_code FROM std_processes
)
SELECT b.source_table, SUM(b.was_cleared) AS cleared_in_batch, SUM(NOT b.was_cleared) AS preserved_in_batch,
    SUM(live.id IS NULL OR NOT (BINARY live.eff_code <=> IF(b.was_cleared, NULL, b.old_eff_code))) AS mismatches
FROM avia_eff_code_backup_20261210 b
LEFT JOIN live ON live.source_table = b.source_table AND live.id = b.row_id
GROUP BY b.source_table;

SELECT 'components' AS source_table, COUNT(*) AS remaining_other_codes FROM components
    WHERE eff_code IS NOT NULL AND BINARY UPPER(TRIM(eff_code)) NOT IN ('L','R')
UNION ALL SELECT 'units', COUNT(*) FROM units WHERE eff_code IS NOT NULL AND BINARY UPPER(TRIM(eff_code)) NOT IN ('L','R')
UNION ALL SELECT 'std_processes', COUNT(*) FROM std_processes WHERE eff_code IS NOT NULL AND BINARY UPPER(TRIM(eff_code)) NOT IN ('L','R');
