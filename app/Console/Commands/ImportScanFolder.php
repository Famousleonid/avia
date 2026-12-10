<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class ImportScanFolder extends Command
{
    protected $signature = 'scan-folder:import {--folder= : Override the source folder} {--state-directory= : Override the local journal and staging directory}';

    protected $description = 'Send newly completed ScanFolder PDFs to the AVIA scan API';

    public function handle(): int
    {
        $folder = $this->option('folder') ?: config('scan_imports.folder');
        $token = (string) config('scan_imports.token');
        $zxingLibrary = config('scan_imports.zxing_library');
        if (! $folder || ! $zxingLibrary || $token === '') {
            $this->error('Configure SCAN_FOLDER_PATH, SCAN_FOLDER_ZXING_LIBRARY and SCAN_IMPORT_TOKEN before importing scans.');

            return self::FAILURE;
        }

        $php = [PHP_BINARY, '-d', 'ffi.enable=1'];
        if (! extension_loaded('ffi')) {
            array_push($php, '-d', 'extension=ffi');
        }
        $process = new Process([
            ...$php, base_path('scan/import_scans.php'),
            '--folder', $folder,
            '--state-directory', $this->option('state-directory') ?: storage_path('app/scan-folder/live'),
            '--pdf-renderer', config('scan_imports.pdf_renderer'),
            '--zxing-library', $zxingLibrary,
            '--url', rtrim((string) config('app.url'), '/') . '/api/scan-imports',
        ], base_path(), ['SCAN_IMPORT_TOKEN' => $token], null, 540);

        try {
            $process->run();
        } catch (ProcessTimedOutException $failure) {
            Log::warning('ScanFolder import reached its time limit. Queued files will be retried.');
            $this->error('ScanFolder import timed out. Queued files will be retried.');

            return self::FAILURE;
        }

        $output = trim($process->getOutput());
        if ($output !== '') {
            $this->line($output);
        }

        if (! $process->isSuccessful()) {
            $error = trim($process->getErrorOutput());
            Log::warning('ScanFolder import did not complete.', ['result' => $output, 'error' => $error]);
            $this->error($error !== '' ? $error : 'See the import journal for the pending files.');

            return self::FAILURE;
        }

        $summary = json_decode($output, true);
        if (! empty($summary['uploaded']) || ! empty($summary['review'])) {
            Log::info('ScanFolder import.', $summary);
        }

        return self::SUCCESS;
    }
}
