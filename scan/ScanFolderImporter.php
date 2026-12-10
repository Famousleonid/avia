<?php

declare(strict_types=1);

namespace Avia\Scan;

use DirectoryIterator;
use Generator;
use PDO;
use RuntimeException;
use UnexpectedValueException;

require_once __DIR__.'/ScanBatchPdf.php';

final class ScanFolderImporter
{
    private const MAX_BYTES = 20 * 1024 * 1024;
    private const READY_SECONDS = 30;

    private ZxingQrReader | PhpQrReader | null $qrReader = null;
    private ScanBatchPdf $pdfTools;

    public function __construct(
        private string $folder,
        private string $state,
        string $renderer,
        private ?string $zxingLibrary,
        private string $endpoint,
        private string $token,
    ) {
        $this->pdfTools = new ScanBatchPdf($renderer);
    }

    public function run(bool $baselineOnly = false): array
    {
        $counts = array_fill_keys(['matched', 'known', 'waiting', 'staged', 'pending', 'uploaded', 'review', 'review_sent', 'review_pending', 'errors'], 0);
        $this->ensureDirectory($this->state);
        $lock = @fopen($this->state.'/run.lock', 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Cannot open the ScanFolder lock.');
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                return $counts + ['busy' => true];
            }

            $this->ensureDirectory($this->state.'/spool');
            $db = new PDO('sqlite:'.$this->state.'/imports.sqlite', null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $db->exec("CREATE TABLE IF NOT EXISTS scans (
                id TEXT PRIMARY KEY, source TEXT NOT NULL, stamp TEXT NOT NULL, original_name TEXT NOT NULL,
                status TEXT NOT NULL CHECK (status IN ('pending', 'uploaded', 'review')),
                qr TEXT, media_id INTEGER, detail TEXT, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                review_code TEXT, review_sent_at TEXT
            )");
            $fields = array_column($db->query('PRAGMA table_info(scans)')->fetchAll(), 'name');
            foreach (['review_code', 'review_sent_at'] as $field) {
                if (! in_array($field, $fields, true)) {
                    $db->exec("ALTER TABLE scans ADD COLUMN {$field} TEXT");
                }
            }
            $db->exec('CREATE INDEX IF NOT EXISTS scans_source_stamp ON scans (source, stamp)');
            $db->exec('CREATE TABLE IF NOT EXISTS split_batches (id TEXT PRIMARY KEY, source TEXT NOT NULL, stamp TEXT NOT NULL)');
            $db->exec('CREATE INDEX IF NOT EXISTS split_batches_source_stamp ON split_batches (source, stamp)');
            $db->exec('CREATE TABLE IF NOT EXISTS scanned_pages (
                id TEXT NOT NULL, page INTEGER NOT NULL, qr TEXT, review_code TEXT, PRIMARY KEY (id, page)
            )');
            $hasBaseline = (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'scan_folder_baseline'")->fetchColumn();
            if ($baselineOnly) {
                $counts['baseline'] = $hasBaseline ? 0 : $this->recordBaseline($db);
                return $counts + ['baseline_initialized' => true];
            }
            $baseline = $hasBaseline ? $db->prepare('SELECT 1 FROM scan_folder_baseline WHERE source = ? AND stamp = ?') : null;
            $deadline = microtime(true) + 480;

            try {
                foreach ($this->scanFiles() as [$path, $name]) {
                    if (microtime(true) >= $deadline - 90) {
                        break;
                    }
                    $counts['matched']++;
                    $counts[$this->stage($db, $path, $name, $baseline)]++;
                }
            } catch (UnexpectedValueException $error) {
                // A temporarily unavailable share must not block staged PDFs.
                $counts['errors']++;
            }

            $this->preparePending($db, $counts, $deadline - 90);
            $this->sendPending($db, $counts, $deadline - 45);
            $this->sendReviews($db, $counts, $deadline);
            $counts['pending'] = (int) $db->query("SELECT count(*) FROM scans WHERE status = 'pending'")->fetchColumn();
            $counts['review_pending'] = (int) $db->query("SELECT count(*) FROM scans WHERE status = 'review' AND review_sent_at IS NULL")->fetchColumn();
            return $counts;
        } finally {
            fclose($lock);
        }
    }

    private function scanFiles(): Generator
    {
        foreach (new DirectoryIterator($this->folder) as $file) {
            $name = $file->getFilename();
            if (str_starts_with($name, '=') && str_ends_with(strtolower($name), '.pdf')
                && ! $file->isLink() && $file->isFile()) {
                yield [$file->getPathname(), $name];
            }
        }
    }

    private function recordBaseline(PDO $db): int
    {
        if ($db->query('SELECT 1 FROM scans LIMIT 1')->fetchColumn()) {
            throw new RuntimeException('Initialize the ScanFolder baseline before the first import.');
        }
        $db->beginTransaction();
        try {
            $db->exec('CREATE TABLE scan_folder_baseline (source TEXT PRIMARY KEY, stamp TEXT NOT NULL)');
            $remember = $db->prepare('INSERT INTO scan_folder_baseline (source, stamp) VALUES (?, ?)');
            $count = 0;
            foreach ($this->scanFiles() as [$path]) {
                $stamp = $this->stamp($path);
                if ($stamp === null) {
                    throw new RuntimeException('A scan changed during initialization. Run the baseline again.');
                }
                $remember->execute([$this->sourceKey($path), json_encode($stamp, JSON_THROW_ON_ERROR)]);
                $count++;
            }
            $db->commit();
            return $count;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    private function stage(PDO $db, string $path, string $name, ?\PDOStatement $baseline): string
    {
        $before = $this->stamp($path);
        if ($before === null) {
            return 'waiting';
        }
        [$created, $device, $inode, $size, $modified] = $before;
        $source = $this->sourceKey($path);
        $stamp = json_encode($before, JSON_THROW_ON_ERROR);
        if ($baseline !== null) {
            $baseline->execute([$source, $stamp]);
            if ($baseline->fetchColumn()) {
                return 'known';
            }
        }
        $known = $db->prepare('SELECT 1 FROM scans WHERE source = :source AND stamp = :stamp
            UNION ALL SELECT 1 FROM split_batches WHERE source = :source AND stamp = :stamp LIMIT 1');
        $known->execute(['source' => $source, 'stamp' => $stamp]);
        if ($known->fetchColumn()) {
            return 'known';
        }
        if ($size === 0 || time() - $modified < self::READY_SECONDS) {
            return 'waiting';
        }

        $partial = $this->state.'/spool/source-copy.tmp';
        try {
            if (! @copy($path, $partial)) {
                return 'errors';
            }
            clearstatcache(true, $partial);
            if (filesize($partial) !== $size || $this->stamp($path) !== $before) {
                return 'waiting';
            }
            $contentKey = hash_file('sha256', $partial);
            if ($contentKey === false) {
                return 'errors';
            }
            $legacy = $this->legacyImportId($db, $source, $before, $contentKey);
            $id = $legacy ?? self::uuid(json_encode([$source, [$created, $device, $inode], $contentKey], JSON_THROW_ON_ERROR));
            foreach (['scans', 'split_batches'] as $table) {
                $existing = $db->prepare("SELECT 1 FROM {$table} WHERE id = ?");
                $existing->execute([$id]);
                if ($existing->fetchColumn()) {
                    $db->prepare("UPDATE {$table} SET stamp = ? WHERE id = ?")->execute([$stamp, $id]);
                    return 'known';
                }
            }
            $staged = $this->spoolFile($id);
            // A restart after the rename and before the journal insert can reuse the staged bytes.
            if ((! is_file($staged) || hash_file('sha256', $staged) !== $contentKey) && ! @rename($partial, $staged)) {
                return 'errors';
            }
            $db->prepare("INSERT INTO scans (id, source, stamp, original_name, status) VALUES (?, ?, ?, ?, 'pending')")
                ->execute([$id, $source, $stamp, $name]);
            return 'staged';
        } finally {
            @unlink($partial);
        }
    }

    private function legacyImportId(PDO $db, string $source, array $current, string $hash): ?string
    {
        [$created, , $inode, $size] = $current;
        $previous = $db->prepare('SELECT id, stamp FROM scans WHERE source = ? ORDER BY rowid DESC');
        $previous->execute([$source]);
        foreach ($previous as $row) {
            $stamp = json_decode($row['stamp'], true, flags: JSON_BIGINT_AS_STRING);
            // Older journals used the Windows birth time and the file ID in the UUID.
            // Recompute that UUID with the new content hash before adopting the old receipt.
            if (! is_array($stamp) || count($stamp) !== 4 || $stamp[2] !== $size
                || ($inode !== 0 && (string) $stamp[1] !== sprintf('%u', $inode))
                || (PHP_OS_FAMILY === 'Windows' && $stamp[0] !== 0 && intdiv($stamp[0], 1_000_000_000) !== $created)) {
                continue;
            }
            $encode = static fn (string $value): string => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $key = '['.$encode($source).', ['.$stamp[0].', '.$stamp[1].'], '.$encode($hash).']';
            if (self::uuid($key) === $row['id']) {
                return $row['id'];
            }
        }
        return null;
    }

    private function preparePending(PDO $db, array &$counts, float $deadline): void
    {
        $markReview = $db->prepare("UPDATE scans SET status = 'review', detail = ?, review_code = ? WHERE id = ?");
        $rememberPage = $db->prepare('INSERT INTO scanned_pages (id, page, qr, review_code) VALUES (?, ?, ?, ?)');
        $lastPage = $db->prepare('SELECT COALESCE(MAX(page), 0) FROM scanned_pages WHERE id = ?');
        $listStarts = $db->prepare('SELECT page, qr, review_code FROM scanned_pages
            WHERE id = ? AND (qr IS NOT NULL OR review_code IS NOT NULL) ORDER BY page');
        $clearPages = $db->prepare('DELETE FROM scanned_pages WHERE id = ?');
        foreach ($db->query("SELECT * FROM scans WHERE status = 'pending' AND qr IS NULL ORDER BY rowid")->fetchAll() as $scan) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $id = $scan['id'];
            $pdf = $this->spoolFile($id);
            try {
                if (! is_file($pdf)) {
                    throw new ScanRetry('The staged PDF is missing.');
                }
                $total = $this->pdfTools->pageCount($pdf);
                $lastPage->execute([$id]);
                $next = (int) $lastPage->fetchColumn() + 1;
                $lastPage->closeCursor();
                for ($page = $next; $page <= $total; $page++) {
                    if (microtime(true) >= $deadline) {
                        return;
                    }
                    $codes = $this->readPageCodes($pdf, $page);
                    $rememberPage->execute([$id, $page, count($codes) === 1 ? $codes[0] : null, count($codes) > 1 ? 'multiple_print_qrs' : null]);
                }
                $listStarts->execute([$id]);
                $starts = $listStarts->fetchAll();
                if ((int) ($starts[0]['page'] ?? 0) !== 1) {
                    array_unshift($starts, ['page' => 1, 'qr' => null, 'review_code' => 'no_print_qr']);
                }
                if (count($starts) === 1) {
                    $start = $starts[0];
                    $reason = $start['review_code'] ?? (filesize($pdf) > self::MAX_BYTES ? 'too_large' : null);
                    if ($reason !== null) {
                        $markReview->execute([null, $reason, $id]);
                        $counts['review']++;
                    } else {
                        $db->prepare('UPDATE scans SET qr = ?, detail = NULL WHERE id = ?')->execute([$start['qr'], $id]);
                    }
                    $clearPages->execute([$id]);
                    continue;
                }
                $this->queueParts($db, $scan, $starts, $total, $deadline, $counts);
            } catch (ScanNeedsReview $error) {
                $markReview->execute([$error->getMessage(), $error->reason, $id]);
                $clearPages->execute([$id]);
                $counts['review']++;
            } catch (ScanRetry $error) {
                if (microtime(true) >= $deadline) {
                    return;
                }
                $db->prepare('UPDATE scans SET detail = ? WHERE id = ?')->execute([$error->getMessage(), $id]);
                $counts['errors']++;
            }
        }
    }

    private function queueParts(PDO $db, array $scan, array $starts, int $total, float $deadline, array &$counts): void
    {
        $id = $scan['id'];
        $source = $this->spoolFile($id);
        $parts = [];
        $paths = [];
        try {
            foreach ($starts as $index => $start) {
                $first = (int) $start['page'];
                $last = (int) ($starts[$index + 1]['page'] ?? ($total + 1)) - 1;
                $partId = self::uuid($id.':pages:'.$first.'-'.$last);
                $path = $this->spoolFile($partId);
                $paths[] = $path;
                $this->pdfTools->extract($source, $first, $last, $path, $deadline);
                $suffix = ' [p'.$first.($first === $last ? '' : '-'.$last).'].pdf';
                $stem = mb_substr(substr($scan['original_name'], 0, -4), 0, 255 - mb_strlen($suffix), 'UTF-8');
                $reason = $start['review_code'] ?? (filesize($path) > self::MAX_BYTES ? 'too_large' : null);
                $parts[] = [$partId, $scan['source'], $scan['stamp'], $stem.$suffix,
                    $reason === null ? 'pending' : 'review', $start['qr'], $reason];
            }
        } catch (ScanNeedsReview $error) {
            foreach ($paths as $path) {
                @unlink($path);
            }
            throw $error;
        }

        $db->beginTransaction();
        try {
            $save = $db->prepare('INSERT INTO scans (id, source, stamp, original_name, status, qr, review_code) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($parts as $part) {
                $save->execute($part);
            }
            $db->prepare('INSERT INTO split_batches (id, source, stamp) VALUES (?, ?, ?)')
                ->execute([$id, $scan['source'], $scan['stamp']]);
            $db->prepare('DELETE FROM scanned_pages WHERE id = ?')->execute([$id]);
            $db->prepare('DELETE FROM scans WHERE id = ?')->execute([$id]);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        $counts['review'] += count(array_filter($parts, static fn (array $part): bool => $part[4] === 'review'));
        @unlink($source);
    }

    private function sendPending(PDO $db, array &$counts, float $deadline): void
    {
        $update = $db->prepare('UPDATE scans SET status = ?, detail = ?, media_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
        $review = $db->prepare("UPDATE scans SET status = 'review', detail = ?, review_code = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        foreach ($db->query("SELECT * FROM scans WHERE status = 'pending' AND qr IS NOT NULL ORDER BY rowid")->fetchAll() as $scan) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $pdf = $this->spoolFile($scan['id']);
            try {
                $mediaId = $this->upload($pdf, $scan, $scan['qr']);
            } catch (ScanNeedsReview $error) {
                $review->execute([$error->getMessage(), $error->reason, $scan['id']]);
                $counts['review']++;
                continue;
            } catch (ScanRetry $error) {
                $update->execute(['pending', $error->getMessage(), null, $scan['id']]);
                $counts['errors']++;
                if ($error->apiUnavailable) {
                    break;
                }
                continue;
            }

            $update->execute(['uploaded', null, $mediaId, $scan['id']]);
            $counts['uploaded']++;
            @unlink($pdf);
        }
    }

    private function sendReviews(PDO $db, array &$counts, float $deadline): void
    {
        $acknowledge = $db->prepare('UPDATE scans SET review_sent_at = CURRENT_TIMESTAMP WHERE id = ?');
        $queued = $db->query("SELECT id, review_code, original_name, detail FROM scans WHERE status = 'review' AND review_sent_at IS NULL ORDER BY rowid")->fetchAll();
        foreach ($queued as $scan) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $fields = [
                'import_id' => $scan['id'],
                'original_name' => $scan['original_name'],
                'reason' => $scan['review_code'] ?? $this->legacyReviewCode((string) $scan['detail']),
            ];
            $pdf = $this->spoolFile($scan['id']);
            if (is_file($pdf) && filesize($pdf) <= self::MAX_BYTES) {
                $fields['pdf'] = new \CURLFile($pdf, 'application/pdf', $scan['original_name']);
            }
            [$sent, $status, $body] = $this->request($fields, pathSuffix: '/reviews');
            if (isset($fields['pdf']) && ($status === 413 || ($status === 422 && isset(json_decode($body, true)['errors']['pdf'])))) {
                // A file rejected by the PDF or size validator can still have a review record.
                unset($fields['pdf']);
                [$sent, $status, $body] = $this->request($fields, pathSuffix: '/reviews');
            }
            $receipt = json_decode($body, true);
            if ($sent && in_array($status, [200, 201], true) && ($receipt['import_id'] ?? null) === $scan['id']
                && is_bool($receipt['has_pdf'] ?? null) && (! isset($fields['pdf']) || $receipt['has_pdf'])) {
                $acknowledge->execute([$scan['id']]);
                $counts['review_sent']++;
                continue;
            }

            $counts['errors']++;
            if (! $sent || in_array($status, [401, 403, 404, 429], true) || $status >= 500) {
                break;
            }
        }
    }

    private function legacyReviewCode(string $detail): string
    {
        return match ($detail) {
            'Expected exactly one AVIA print QR on the first page.' => 'ambiguous_print_qr',
            'The first PDF page could not be rendered.' => 'unreadable_pdf',
            'PDF exceeds the AVIA upload limit (20 MiB).', 'AVIA rejected this scan (HTTP 413).' => 'too_large',
            'AVIA rejected this scan (HTTP 409).' => 'import_conflict',
            'AVIA rejected this scan (HTTP 410).' => 'deleted_attachment',
            'AVIA rejected this scan (HTTP 415).' => 'invalid_pdf',
            'AVIA rejected this scan (HTTP 422).' => 'upload_rejected',
            default => 'review_required',
        };
    }

    private function readPageCodes(string $pdf, int $page): array
    {
        $imageBase = $pdf.'.qr-page';
        $cornerBase = $imageBase.'.corner';
        $recoveryBase = $imageBase.'.recovery';
        $png = $this->zxingLibrary === null;
        $extension = $png ? '.png' : '.pgm';
        $image = $imageBase.$extension;
        $corner = $cornerBase.$extension;
        $recovery = $recoveryBase.'.png';
        try {
            $exit = $this->pdfTools->render($pdf, $page, $imageBase, $png);
            if (in_array($exit, [1, 2, 3, 99], true)) {
                throw new ScanNeedsReview('unreadable_pdf', 'A PDF page could not be rendered.');
            }
            if ($exit !== 0 || ! is_file($image)) {
                throw new ScanRetry('The PDF renderer is unavailable.');
            }
            $codes = $this->readAviaCodes($image);
            if ($codes !== []) {
                return $codes;
            }
            if ($this->pdfTools->render($pdf, $page, $cornerBase, $png, topRight: true) !== 0 || ! is_file($corner)) {
                throw new ScanRetry('The upper-right QR area could not be rendered.');
            }
            $codes = $this->readAviaCodes($corner);
            if ($codes !== [] || ! $png) {
                return $codes;
            }
            if ($this->pdfTools->renderQrRecovery($pdf, $page, $recoveryBase) !== 0 || ! is_file($recovery)) {
                throw new ScanRetry('The wider QR area could not be rendered.');
            }
            return $this->readAviaCodes($recovery, smoothHalftone: true);
        } finally {
            @unlink($image);
            @unlink($corner);
            @unlink($recovery);
        }
    }

    private function readAviaCodes(string $image, bool $smoothHalftone = false): array
    {
        try {
            $this->initializeQrReader();
            $detected = $this->qrReader instanceof PhpQrReader
                ? $this->qrReader->read($image, $smoothHalftone)
                : $this->qrReader->read($image);
        } catch (\FFI\Exception | RuntimeException $error) {
            throw new ScanRetry('Cannot read the QR codes on a PDF page.');
        }
        return array_values(array_unique(preg_grep('~\Ahttps://aviatechnik\.ca/p/[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{12}\z~', $detected)));
    }

    public function initializeQrReader(): void
    {
        $this->qrReader ??= $this->zxingLibrary === null ? new PhpQrReader() : new ZxingQrReader($this->zxingLibrary);
    }

    private function upload(string $pdf, array $scan, string $qr): int
    {
        if (! is_file($pdf)) {
            throw new ScanRetry('The staged PDF is missing.');
        }
        [$sent, $status, $body] = $this->request([
            'import_id' => $scan['id'], 'qr' => $qr,
            'pdf' => new \CURLFile($pdf, 'application/pdf', $scan['original_name']),
        ]);
        if (in_array($status, [409, 410, 413, 415, 422], true)) {
            $response = json_decode($body, true);
            $reason = match ($status) {
                409 => 'import_conflict',
                410 => 'deleted_attachment',
                413 => 'too_large',
                415 => 'invalid_pdf',
                default => match ($response['code'] ?? null) {
                    'invalid_print_qr' => 'invalid_print_qr',
                    'unresolved_print_mark' => 'unresolved_print_mark',
                    default => isset($response['errors']['pdf']) ? 'invalid_pdf' : 'upload_rejected',
                },
            };
            throw new ScanNeedsReview($reason, "AVIA rejected this scan (HTTP {$status}).");
        }
        if (! $sent || ! in_array($status, [200, 201], true)) {
            throw new ScanRetry($status ? "AVIA is unavailable for upload (HTTP {$status})." : 'No valid confirmation received from AVIA.', true);
        }
        $receipt = json_decode($body, true);
        $mediaId = $receipt['media_id'] ?? null;
        if (($receipt['import_id'] ?? null) !== $scan['id'] || ! is_int($mediaId) || $mediaId <= 0) {
            throw new ScanRetry('AVIA did not confirm this import ID.', true);
        }
        return $mediaId;
    }

    public function verifyApi(): void
    {
        // The upload controller rejects the empty request before any write.
        [$sent, $status, $body] = $this->request('{}', ['Content-Type: application/json']);
        $errors = json_decode($body, true)['errors'] ?? [];
        if (! $sent || $status !== 422 || ! isset($errors['pdf'], $errors['qr'], $errors['import_id'])) {
            throw new \InvalidArgumentException($status === 401
                ? 'Production AVIA rejected SCAN_IMPORT_TOKEN. Check the matching token in its .env.'
                : 'Could not validate the scan API over HTTPS'.($status ? " (HTTP {$status})." : '. Check the PHP TLS trust bundle and the bridge connection.'));
        }
    }

    public function reportSchedule(int $nextRunAt): bool
    {
        [$sent, $status] = $this->request(['next_run_at' => $nextRunAt], [], '/schedule', 5);

        return $sent && $status === 200;
    }

    private function request(array|string $fields, array $headers = [], string $pathSuffix = '', int $timeout = 35): array
    {
        $handle = curl_init(rtrim($this->endpoint, '/').$pathSuffix);
        $body = '';
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $fields,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$this->token, 'Accept: application/json', ...$headers],
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use (&$body): int {
                if (strlen($body) + strlen($data) > 16384) {
                    return 0;
                }
                $body .= $data;
                return strlen($data);
            },
        ];
        if (self::localEndpoint($this->endpoint)) {
            $options[CURLOPT_PROXY] = '';
        }
        try {
            curl_setopt_array($handle, $options);
            $sent = curl_exec($handle);
            $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        } finally {
            curl_close($handle);
        }
        return [$sent, $status, $body];
    }

    private function sourceKey(string $path): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return mb_strtolower(str_replace('/', '\\', $path), 'UTF-8');
        }
        return $path;
    }

    private function stamp(string $path): ?array
    {
        clearstatcache(true, $path);
        $data = @stat($path);
        return $data ? [$data['ctime'], $data['dev'], $data['ino'], $data['size'], $data['mtime']] : null;
    }

    private function spoolFile(string $id): string
    {
        return $this->state.'/spool/'.$id.'.pdf';
    }

    private function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create the ScanFolder state directory.');
        }
    }

    public static function localEndpoint(string $endpoint): bool
    {
        return in_array(parse_url($endpoint, PHP_URL_HOST), ['avia.loc', 'localhost', '127.0.0.1', '[::1]'], true);
    }

    private static function uuid(string $key): string
    {
        $hash = sha1(hex2bin('6ba7b8119dad11d180b400c04fd430c8').$key);
        $variant = dechex((hexdec($hash[16]) & 3) | 8);
        return substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-5'.substr($hash, 13, 3).'-'.$variant.substr($hash, 17, 3).'-'.substr($hash, 20, 12);
    }
}

final class ScanNeedsReview extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}

final class ScanRetry extends RuntimeException
{
    public function __construct(string $message, public bool $apiUnavailable = false)
    {
        parent::__construct($message);
    }
}
