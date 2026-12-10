<?php

// Oracle access is read-only. --send uploads the snapshot to AVIA, not to Oracle.
$options = getopt('', ['output:', 'send', 'check']);
if (!$options) {
    fwrite(STDERR, "Use --check, --output=path or --send.\n");
    exit(1);
}

$openWorkorders = <<<'SQL'
WITH open_workorders AS (
    SELECT WOO_AUTO_KEY, UPPER(TRIM(SI_NUMBER)) AS WO_NUMBER,
           COUNT(*) OVER (PARTITION BY UPPER(TRIM(SI_NUMBER))) AS IDENTITIES
    FROM QCTL.WO_OPERATION
    WHERE WO_DISP = 'WIP' AND REGEXP_LIKE(UPPER(TRIM(SI_NUMBER)), '^W[0-9]{1,20}$')
)
SQL;

$sql = $openWorkorders."\n".<<<'SQL'
SELECT wo.WO_NUMBER, UPPER(TRIM(pm.PN)) AS PART_NUMBER,
       GREATEST(SUM(NVL(b.QTY_ISSUED, 0)), 0) AS ISSUED,
       GREATEST(SUM(NVL(b.QTY_RESERVED, 0)), 0) AS RESERVED
FROM open_workorders wo
LEFT JOIN QCTL.WO_BOM b ON b.WOO_AUTO_KEY = wo.WOO_AUTO_KEY
    AND (b.QTY_NEEDED > 0 OR b.QTY_ISSUED <> 0 OR b.QTY_RESERVED <> 0)
LEFT JOIN QCTL.PARTS_MASTER pm ON pm.PNM_AUTO_KEY = b.PNM_AUTO_KEY
WHERE wo.IDENTITIES = 1
GROUP BY wo.WO_NUMBER, UPPER(TRIM(pm.PN))
SQL;

$purchaseSql = $openWorkorders."\n".<<<'SQL'
SELECT wo.WO_NUMBER, UPPER(TRIM(pm.PN)) AS PART_NUMBER, TRIM(ph.PO_NUMBER) AS PO_NUMBER,
       SUM(NVL(pw.QTY_ORDERED, 0)) AS ORDERED, SUM(NVL(pw.QTY_REC, 0)) AS RECEIVED,
       TO_CHAR(pd.NEXT_DELIVERY_DATE, 'YYYY-MM-DD') AS DELIVERY_DATE
FROM open_workorders wo
JOIN QCTL.WO_BOM b ON b.WOO_AUTO_KEY = wo.WOO_AUTO_KEY
JOIN QCTL.PURCHASE_WO pw ON pw.WOB_AUTO_KEY = b.WOB_AUTO_KEY
JOIN QCTL.PO_DETAIL pd ON pd.POD_AUTO_KEY = pw.POD_AUTO_KEY
JOIN QCTL.PO_HEADER ph ON ph.POH_AUTO_KEY = pd.POH_AUTO_KEY
JOIN QCTL.PARTS_MASTER pm ON pm.PNM_AUTO_KEY = pd.PNM_AUTO_KEY
WHERE wo.IDENTITIES = 1 AND TRIM(pm.PN) IS NOT NULL AND TRIM(ph.PO_NUMBER) IS NOT NULL
GROUP BY wo.WO_NUMBER, UPPER(TRIM(pm.PN)), TRIM(ph.PO_NUMBER), TO_CHAR(pd.NEXT_DELIVERY_DATE, 'YYYY-MM-DD')
ORDER BY wo.WO_NUMBER, PART_NUMBER, DELIVERY_DATE NULLS LAST, PO_NUMBER
SQL;

$alternateSql = <<<'SQL'
SELECT UPPER(TRIM(pn.PN)) AS PART_NUMBER, UPPER(TRIM(alt.PN)) AS ALTERNATE
FROM QCTL.ALTERNATES_PARTS_MASTER apm
JOIN QCTL.ALTERNATE_TYPE_CODES code ON code.ATC_AUTO_KEY = apm.ATC_AUTO_KEY
JOIN QCTL.PARTS_MASTER pn ON pn.PNM_AUTO_KEY = apm.PNM_AUTO_KEY
JOIN QCTL.PARTS_MASTER alt ON alt.PNM_AUTO_KEY = apm.ALT_PNM_AUTO_KEY
WHERE code.ALT_TYPE_CODE = 'M' AND pn.PN IS NOT NULL AND alt.PN IS NOT NULL
SQL;

function selectRows($conn, string $sql): Generator
{
    $statement = oci_parse($conn, $sql);
    if (!$statement || !@oci_execute($statement, OCI_NO_AUTO_COMMIT)) {
        throw new RuntimeException('Quantum parts SELECT failed.');
    }
    try {
        while ($row = oci_fetch_assoc($statement)) yield $row;
        if (oci_error($statement)) {
            throw new RuntimeException('Quantum parts result could not be read completely.');
        }
    } finally {
        oci_free_statement($statement);
    }
}

try {
    $conn = @oci_connect(getenv('ORACLE_USER'), getenv('ORACLE_PASS'), getenv('ORACLE_DSN') ?: 'MAXQPROD', 'AL32UTF8');
    if (!$conn) {
        throw new RuntimeException('Quantum connection failed.');
    }
    $exportedAt = gmdate('c');
    $workorders = [];
    $reserved = [];
    $reservedPartNumbers = [];
    $partCount = 0;
    $reservedCount = 0;
    foreach (selectRows($conn, $sql) as $row) {
        $wo = $row['WO_NUMBER'];
        $workorders[$wo] ??= [];
        $pn = $row['PART_NUMBER'];
        if ($pn === null) continue;
        $workorders[$wo][$pn] = (float) $row['ISSUED'];
        $partCount++;
        if ((float) $row['RESERVED'] > 0) {
            $reserved[$wo][$pn] = (float) $row['RESERVED'];
            $reservedPartNumbers[$pn] = true;
            $reservedCount++;
        }
    }
    $alternates = [];
    foreach (selectRows($conn, $alternateSql) as $row) {
        $pn = $row['PART_NUMBER'];
        $alt = $row['ALTERNATE'];
        if ($pn === $alt) continue;
        if (isset($reservedPartNumbers[$pn])) $alternates[$pn][$alt] = $alt;
        if (isset($reservedPartNumbers[$alt])) $alternates[$alt][$pn] = $pn;
    }
    $purchases = [];
    $purchaseCount = 0;
    foreach (selectRows($conn, $purchaseSql) as $row) {
        // The wire row is [P/N, PO number, ordered for WO, received for WO, delivery date].
        $purchases[$row['WO_NUMBER']][] = [$row['PART_NUMBER'], $row['PO_NUMBER'],
            (float) $row['ORDERED'], (float) $row['RECEIVED'], $row['DELIVERY_DATE']];
        $purchaseCount++;
    }
    oci_close($conn);
    if (!$workorders || !$partCount) {
        throw new RuntimeException('Quantum returned an empty KIT issue snapshot.');
    }

    $payload = json_encode([
        'version' => 1, 'exported_at' => $exportedAt, 'wo_count' => count($workorders),
        'part_count' => $partCount, 'workorders' => $workorders,
        'reserved_count' => $reservedCount, 'reserved' => $reserved,
        'manufacturer_alternates' => array_map('array_values', $alternates),
        'purchase_count' => $purchaseCount, 'purchases' => $purchases,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    if (isset($options['output']) && file_put_contents($options['output'], $payload, LOCK_EX) === false) {
        throw new RuntimeException('Could not write the local KIT issue export.');
    }
    if (isset($options['send'])) {
        $token = getenv('AVIA_SYNC_API_TOKEN');
        if (!$token) {
            throw new RuntimeException('AVIA_SYNC_API_TOKEN is required to upload.');
        }
        $curl = curl_init('https://aviatechnik.ca/api/quantum/kit-issues');
        curl_setopt_array($curl, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer '.$token],
            CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 60,
        ]);
        $response = curl_exec($curl);
        $http = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if ($http !== 200 || $response === false || (json_decode($response, true)['success'] ?? null) !== true) {
            throw new RuntimeException('KIT issue upload failed (HTTP '.$http.').');
        }
    }
    printf("KIT issues: %d workorders, %d part numbers, %d purchase groups, %d bytes%s\n", count($workorders), $partCount, $purchaseCount, strlen($payload),
        isset($options['send']) ? ' uploaded' : ' read');
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
