<?php

declare(strict_types=1);

use Avia\Scan\ScanFolderImporter;

require __DIR__.'/ScanFolderImporter.php';
require __DIR__.'/ZxingQrReader.php';
require __DIR__.'/PhpQrReader.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    return;
}

try {
    $options = getopt('', ['folder:', 'state-directory:', 'pdf-renderer:', 'zxing-library:', 'url:', 'baseline-only', 'verify-api', 'next-run-at:']);
    foreach (['folder', 'state-directory', 'pdf-renderer', 'url'] as $option) {
        if (! is_string($options[$option] ?? null) || $options[$option] === '') {
            throw new InvalidArgumentException("The --{$option} option is required.");
        }
    }
    $baselineOnly = array_key_exists('baseline-only', $options);
    $verifyApi = array_key_exists('verify-api', $options);
    $zxingLibrary = $options['zxing-library'] ?? null;
    if ($zxingLibrary !== null && (! is_string($zxingLibrary) || $zxingLibrary === '')) {
        throw new InvalidArgumentException('Supply a valid path for --zxing-library.');
    }
    $token = (string) getenv('SCAN_IMPORT_TOKEN');
    if ((! $baselineOnly || $verifyApi) && ($token === '' || strpbrk($token, "\r\n") !== false)) {
        throw new InvalidArgumentException('Configure SCAN_IMPORT_TOKEN in the worker environment.');
    }
    $url = parse_url($options['url']);
    if (! isset($url['host']) || isset($url['user']) || isset($url['pass'])
        || (($url['scheme'] ?? '') !== 'https' && (($url['scheme'] ?? '') !== 'http' || ! ScanFolderImporter::localEndpoint($options['url'])))) {
        throw new InvalidArgumentException('The AVIA upload URL requires HTTPS outside local development.');
    }
    foreach (['curl', 'pdo_sqlite', 'mbstring', $zxingLibrary === null ? 'gd' : 'ffi'] as $extension) {
        if (! extension_loaded($extension)) {
            throw new InvalidArgumentException("Enable the PHP {$extension} extension for the ScanFolder worker.");
        }
    }
    $importer = new ScanFolderImporter(
        realpath($options['folder']) ?: $options['folder'],
        $options['state-directory'],
        $options['pdf-renderer'],
        $zxingLibrary,
        $options['url'],
        $token,
    );
    if ($baselineOnly) {
        try {
            $importer->initializeQrReader();
        } catch (\FFI\Exception | RuntimeException $error) {
            throw new InvalidArgumentException('The configured ScanFolder QR decoder could not be initialized.');
        }
    }
    if ($verifyApi) {
        $importer->verifyApi();
    }
    $nextRunAt = filter_var($options['next-run-at'] ?? null, FILTER_VALIDATE_INT);
    $scheduleReported = null;
    if (! $baselineOnly && $nextRunAt !== false) {
        try {
            $scheduleReported = $importer->reportSchedule($nextRunAt);
        } catch (Throwable) {
            $scheduleReported = false;
        }
    }
    $counts = $importer->run($baselineOnly);
    if ($scheduleReported !== null) {
        $counts['schedule_reported'] = $scheduleReported;
    }
    echo json_encode($counts, JSON_THROW_ON_ERROR).PHP_EOL;
    exit($counts['errors'] > 0 ? 1 : 0);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
} catch (Throwable $error) {
    fwrite(STDERR, 'ScanFolder could not complete ('.get_class($error).'). Check PHP extensions and the permissions on the state directory.'.PHP_EOL);
}
exit(1);
