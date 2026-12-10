<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorkorderScanReview extends Model
{
    public const REASONS = [
        'no_print_qr' => 'No readable AVIA QR code was found on the first page.',
        'multiple_print_qrs' => 'The first page contains more than one AVIA QR code.',
        'ambiguous_print_qr' => 'The first page did not have a single readable AVIA QR code.',
        'invalid_print_qr' => 'The QR code is not a valid AVIA print link.',
        'unresolved_print_mark' => 'The QR code does not match a work order and process in AVIA.',
        'unreadable_pdf' => 'The first page could not be opened.',
        'invalid_pdf' => 'AVIA could not validate the file as a PDF.',
        'too_large' => 'The PDF exceeds the 20 MiB upload limit.',
        'import_conflict' => 'This import ID is already in use by a different scan.',
        'deleted_attachment' => 'The attachment for this import was deleted.',
        'upload_rejected' => 'AVIA rejected the scan upload.',
        'review_required' => 'The scan requires review. The importer did not record a more specific reason.',
    ];

    public $incrementing = false;

    protected $keyType = 'string';

    public function pdfPath(): ?string
    {
        return $this->file_sha256 ? "scan-reviews/{$this->getKey()}/{$this->file_sha256}.pdf" : null;
    }
}
