-- Run against the selected AVIA database before applying the cleanup.
WITH codes AS (
    SELECT 'components' AS source_table, eff_code, deleted_at IS NOT NULL AS archived FROM components
    UNION ALL SELECT 'units', eff_code, deleted_at IS NOT NULL FROM units
    UNION ALL SELECT 'std_processes', eff_code, 0 FROM std_processes
)
SELECT source_table,
    SUM(eff_code IS NOT NULL AND BINARY UPPER(TRIM(eff_code)) NOT IN ('L', 'R')) AS will_clear,
    SUM(eff_code IS NOT NULL AND BINARY UPPER(TRIM(eff_code)) IN ('L', 'R')) AS will_keep,
    SUM(archived AND eff_code IS NOT NULL AND BINARY UPPER(TRIM(eff_code)) NOT IN ('L', 'R')) AS archived_to_clear,
    SUM(eff_code IS NOT NULL AND BINARY UPPER(TRIM(eff_code)) IN ('LH', 'RH')) AS lh_rh_to_clear
FROM codes GROUP BY source_table;

SELECT COUNT(*) AS derived_std_rows_to_refresh, COUNT(DISTINCT workorder_id) AS workorders
FROM workorder_std_process_items;
