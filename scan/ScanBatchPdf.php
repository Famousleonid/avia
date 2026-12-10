<?php

declare(strict_types=1);

namespace Avia\Scan;

final class ScanBatchPdf
{
    public function __construct(private string $renderer)
    {
    }

    public function pageCount(string $pdf): int
    {
        $info = $pdf.'.info.tmp';
        try {
            $exit = $this->run([$this->companion('pdfinfo'), $pdf], output: $info);
            $output = @file_get_contents($info);
            if ($exit !== 0 || $output === false || ! preg_match('/^Pages:\s+([1-9][0-9]*)\s*$/m', $output, $match)) {
                throw new ScanNeedsReview('unreadable_pdf', 'The PDF page count could not be read.');
            }
            return (int) $match[1];
        } finally {
            @unlink($info);
        }
    }

    public function render(string $pdf, int $page, string $output, bool $png, bool $topRight = false): int
    {
        // Render just the rightmost 13% of the header at a higher resolution.
        $scale = $topRight
            ? ['-scale-to-x', '6400', '-scale-to-y', '-1', '-x', '5568', '-y', '0', '-W', '832', '-H', '880']
            : ['-scale-to', '3600'];
        $command = [$this->renderer, '-f', (string) $page, '-l', (string) $page, '-singlefile', ...$scale, '-gray'];
        if ($png) {
            $command[] = '-png';
        }
        array_push($command, $pdf, $output);
        return $this->run($command);
    }

    public function renderQrRecovery(string $pdf, int $page, string $output): int
    {
        // Keep the rightmost 20% at the pixel width of a 300 DPI Letter scan.
        return $this->run([$this->renderer, '-f', (string) $page, '-l', (string) $page, '-singlefile',
            '-scale-to-x', '2550', '-scale-to-y', '-1', '-x', '2040', '-y', '0', '-W', '510', '-H', '350',
            '-gray', '-png', $pdf, $output]);
    }

    public function extract(string $source, int $first, int $last, string $destination, float $deadline): void
    {
        if (is_file($destination)) {
            return;
        }

        $dir = dirname($destination);
        $stem = basename($destination, '.pdf');
        $partial = $stem.'.extract.tmp';
        $pages = [];
        for ($page = $first; $page <= $last; $page++) {
            $pages[] = $stem.'-page-'.$page.'.tmp';
        }
        $temporary = [...$pages, $partial];
        try {
            $exit = $this->run([
                $this->companion('pdfseparate'), '-f', (string) $first, '-l', (string) $last, basename($source), $stem.'-page-%d.tmp',
            ], $dir, deadline: $deadline);
            if ($exit !== 0 || ! is_file($dir.'/'.$pages[0]) || ! is_file($dir.'/'.end($pages))) {
                throw new ScanNeedsReview('unreadable_pdf', 'The PDF pages could not be separated.');
            }

            // Bound Windows command-line length for packets with many pages.
            for ($level = 0; count($pages) > 80; $level++) {
                $merged = [];
                foreach (array_chunk($pages, 80) as $part => $chunk) {
                    $group = $stem.'-merge-'.$level.'-'.$part.'.tmp';
                    $temporary[] = $group;
                    $this->merge($chunk, $group, $dir, $deadline);
                    $merged[] = $group;
                }
                $pages = $merged;
            }
            $this->merge($pages, $partial, $dir, $deadline);
            if (! @rename($dir.'/'.$partial, $destination)) {
                throw new ScanRetry('Cannot save the separated PDF.');
            }
        } finally {
            foreach ($temporary as $file) {
                @unlink($dir.'/'.$file);
            }
        }
    }

    private function merge(array $sources, string $destination, string $dir, float $deadline): void
    {
        if (count($sources) === 1) {
            if (! @copy($dir.'/'.$sources[0], $dir.'/'.$destination)) {
                throw new ScanRetry('Cannot save a page of the separated PDF.');
            }
        } elseif ($this->run([$this->companion('pdfunite'), ...$sources, $destination], $dir, deadline: $deadline) !== 0
            || ! is_file($dir.'/'.$destination)) {
            throw new ScanNeedsReview('unreadable_pdf', 'The PDF pages could not be assembled.');
        }
    }

    private function companion(string $tool): string
    {
        $binary = $tool.(PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        if (dirname($this->renderer) === '.') {
            return $binary;
        }
        $path = dirname($this->renderer).DIRECTORY_SEPARATOR.$binary;
        if (! is_file($path)) {
            throw new ScanRetry('Missing Poppler tool: '.$binary.'.');
        }
        return $path;
    }

    private function run(array $command, ?string $dir = null, ?string $output = null, ?float $deadline = null): int
    {
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $deadline = min($deadline ?? INF, microtime(true) + 45);
        if (microtime(true) >= $deadline) {
            throw new ScanRetry('The PDF processing time limit was reached.');
        }
        $tool = @proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $output ?? $null, 'w'], 2 => ['file', $null, 'w']], $pipes, $dir, options: ['bypass_shell' => true]);
        if (! is_resource($tool)) {
            throw new ScanRetry('Cannot start a Poppler PDF tool.');
        }
        do {
            $status = proc_get_status($tool);
            if (! $status['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($tool, 9);
                proc_close($tool);
                throw new ScanRetry('A Poppler PDF tool reached its time limit.');
            }
            usleep(50_000);
        } while (true);
        $closed = proc_close($tool);
        if ($status['exitcode'] === -1) {
            return $closed;
        }
        return $status['exitcode'];
    }
}
