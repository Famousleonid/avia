<?php

namespace Tests\Unit;

use Avia\Scan\ScanFolderImporter;
use PDO;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

require_once __DIR__.'/../../scan/ScanFolderImporter.php';

final class ScanFolderImporterTest extends TestCase
{
    private string $scratch;
    private string $folder;
    private string $state;
    private ScanFolderImporter $importer;

    protected function setUp(): void
    {
        $this->scratch = dirname(__DIR__, 2).'/storage/framework/testing/avia-scan-'.bin2hex(random_bytes(8));
        $this->folder = $this->scratch.DIRECTORY_SEPARATOR.'source';
        $this->state = $this->scratch.DIRECTORY_SEPARATOR.'state';
        mkdir($this->folder, 0700, true);
        $this->importer = new ScanFolderImporter($this->folder, $this->state, 'pdftoppm', 'unused', 'http://avia.loc/api/scan-imports', 'test');
        $this->importer->run();
    }

    protected function tearDown(): void
    {
        foreach ([$this->folder, $this->state.DIRECTORY_SEPARATOR.'spool', $this->state] as $directory) {
            foreach (new \FilesystemIterator($directory) as $file) {
                if ($file->isFile()) {
                    unlink($file->getPathname());
                }
            }
            rmdir($directory);
        }
        rmdir($this->scratch);
    }

    public function test_receipt_from_previous_worker_is_reused_for_same_file(): void
    {
        $name = '=existing.pdf';
        $path = $this->folder.DIRECTORY_SEPARATOR.$name;
        $content = '%PDF-1.7 test of the imported file identity';
        file_put_contents($path, $content);
        touch($path, time() - 120);
        $stat = stat($path);
        $windows = PHP_OS_FAMILY === 'Windows';
        $birthNs = $windows ? $stat['ctime'] * 1_000_000_000 + 123 : 0;
        $inode = $stat['ino'] ? sprintf('%u', $stat['ino']) : '9223372036920247099';
        $source = $windows ? mb_strtolower(str_replace('/', '\\', $path), 'UTF-8') : $path;
        $sourceJson = json_encode($source, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $content);
        $uuid = Uuid::uuid5(Uuid::NAMESPACE_URL, "[{$sourceJson}, [{$birthNs}, {$inode}], \"{$hash}\"]")->toString();
        $oldStamp = sprintf('[%d, %s, %d, %d]', $birthNs, $inode, strlen($content), $stat['mtime'] * 1_000_000_000);
        $journal = new PDO('sqlite:'.$this->state.'/imports.sqlite');
        $journal->prepare("INSERT INTO scans (id, source, stamp, original_name, status, media_id) VALUES (?, ?, ?, ?, 'uploaded', 101)")
            ->execute([$uuid, $source, $oldStamp, $name]);

        $counts = $this->importer->run();
        $this->assertSame(1, $counts['known']);
        $this->assertSame(0, $counts['staged']);
        $this->assertSame(0, $counts['uploaded']);
        $receipts = $journal->query('SELECT id, stamp, media_id FROM scans')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $receipts);
        $this->assertSame($uuid, $receipts[0]['id']);
        $this->assertSame(101, (int) $receipts[0]['media_id']);
        $this->assertNotSame($oldStamp, $receipts[0]['stamp']);
        $this->assertSame(1, $this->importer->run()['known']);
    }

    public function test_baseline_skips_existing_scan_and_initializes_only_once(): void
    {
        $existing = $this->folder.DIRECTORY_SEPARATOR.'=previous.pdf';
        file_put_contents($existing, 'previous scan');
        touch($existing, time() - 120);

        $initial = $this->importer->run(true);
        $this->assertTrue($initial['baseline_initialized']);
        $this->assertSame(1, $initial['baseline']);
        $this->assertSame(0, $initial['uploaded']);

        file_put_contents($this->folder.DIRECTORY_SEPARATOR.'=next.pdf', 'new scan');
        $this->assertSame(0, $this->importer->run(true)['baseline']);
        $counts = $this->importer->run();
        $this->assertSame(2, $counts['matched']);
        $this->assertSame(1, $counts['known']);
        $this->assertSame(1, $counts['waiting']);
    }
}
