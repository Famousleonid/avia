<?php

namespace App\Services;

use App\Models\Manual;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;

/** Reviewed workbook print exports. PDF bytes are served without HTML reflow. */
class ManualPrintForms
{
    public const KINDS = ['disassembly' => 'Disassembly', 'assembly' => 'Assembly'];

    private string $root;

    public function __construct(?string $root = null)
    {
        $this->root = $root ?? resource_path('manual-print-forms');
    }

    private function directory(Manual $manual, string $kind): string
    {
        if (!isset(self::KINDS[$kind]) || (int) $manual->id < 1) {
            throw new InvalidArgumentException('Invalid manual or print form.');
        }

        return $this->root.'/'.(int) $manual->id.'/'.$kind;
    }

    public function resolve(Manual $manual, string $kind): ?string
    {
        $directory = $this->directory($manual, $kind);
        $manifest = $directory.'/current.json';
        if (!is_file($manifest) || !is_readable($manifest)) {
            return null;
        }
        $data = json_decode(file_get_contents($manifest), true);
        if (!is_array($data) || ($data['version'] ?? null) !== 1
            || ($data['manual_id'] ?? null) !== (int) $manual->id
            || ($data['manual_number'] ?? null) !== (string) $manual->number
            || ($data['lib'] ?? null) !== (string) $manual->lib
            || ($data['kind'] ?? null) !== $kind
            || !is_string($data['pdf_sha256'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $data['pdf_sha256'] ?? '')) {
            return null;
        }
        $path = $directory.'/'.$data['pdf_sha256'].'.pdf';

        return is_file($path) && is_readable($path) && hash_equals($data['pdf_sha256'], hash_file('sha256', $path)) ? $path : null;
    }

    public function prepare(Manual $manual, string $kind, string $pdf, string $workbook, string $sheet): array
    {
        $this->directory($manual, $kind);
        if (!is_file($pdf) || !is_readable($pdf) || filesize($pdf) > 50 * 1024 * 1024
            || file_get_contents($pdf, false, null, 0, 5) !== '%PDF-') {
            throw new InvalidArgumentException('A reviewed PDF export (up to 50 MB) is required.');
        }
        if (!is_file($workbook) || !in_array(strtolower(pathinfo($workbook, PATHINFO_EXTENSION)), ['xls', 'xlsx'], true)) {
            throw new InvalidArgumentException('The source XLS/XLSX workbook is required.');
        }
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($workbook);
        if (!in_array($sheet, $reader->listWorksheetNames($workbook), true)) {
            throw new InvalidArgumentException('The exact source sheet was not found in the workbook.');
        }

        return [
            'version' => 1, 'manual_id' => (int) $manual->id,
            'manual_number' => (string) $manual->number, 'lib' => (string) $manual->lib,
            'kind' => $kind, 'pdf_sha256' => hash_file('sha256', $pdf),
            'source_file' => basename($workbook), 'source_sha256' => hash_file('sha256', $workbook),
            'source_sheet' => $sheet,
        ];
    }

    public function install(Manual $manual, string $kind, string $pdf, array $manifest, bool $replace = false): void
    {
        $directory = $this->directory($manual, $kind);
        if (($manifest['manual_id'] ?? null) !== (int) $manual->id
            || ($manifest['manual_number'] ?? null) !== (string) $manual->number
            || ($manifest['lib'] ?? null) !== (string) $manual->lib
            || ($manifest['kind'] ?? null) !== $kind
            || ($manifest['pdf_sha256'] ?? null) !== hash_file('sha256', $pdf)) {
            throw new InvalidArgumentException('Print form identity or PDF changed after review.');
        }
        File::ensureDirectoryExists($directory);
        $lock = fopen($directory.'/.import.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the print form for import.');
        }
        try {
            $current = $directory.'/current.json';
            $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
            if (is_file($current) && file_get_contents($current) !== $json && !$replace) {
                throw new RuntimeException('A different print form is already installed. Review it before using --replace.');
            }
            // Keep previous PDF revisions; switch the manifest only after a complete copy.
            $target = $directory.'/'.$manifest['pdf_sha256'].'.pdf';
            if (!is_file($target) || hash_file('sha256', $target) !== $manifest['pdf_sha256']) {
                $bytes = file_get_contents($pdf);
                if (hash('sha256', $bytes) !== $manifest['pdf_sha256']) {
                    throw new RuntimeException('PDF changed during import. Review it again.');
                }
                File::replace($target, $bytes);
            }
            File::replace($current, $json);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
