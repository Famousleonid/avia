<?php

declare(strict_types=1);

namespace Avia\Scan;

use FFI;
use RuntimeException;

final class ZxingQrReader
{
    private const LUMINANCE = 0x01000000;

    private FFI $library;
    private int $qrFormat;

    public function __construct(string $path)
    {
        $this->library = FFI::cdef(<<<'C'
            void* ZXing_ImageView_new(const char* data, int width, int height, int format, int rowStride, int pixStride);
            void ZXing_ImageView_delete(void* image);
            int ZXing_BarcodeFormatFromString(const char* format);
            int ZXing_Barcode_format(const void* barcode);
            char* ZXing_Barcode_bytes(const void* barcode, int* length);
            void* ZXing_ReadBarcodes(const void* image, const void* options);
            int ZXing_Barcodes_size(const void* barcodes);
            const void* ZXing_Barcodes_at(const void* barcodes, int index);
            void ZXing_Barcodes_delete(void* barcodes);
            void ZXing_free(void* pointer);
            C, $path);
        $this->qrFormat = $this->library->ZXing_BarcodeFormatFromString('QRCode');
    }

    public function read(string $file): array
    {
        $pgm = @file_get_contents($file);
        if ($pgm === false || ! preg_match('/\AP5\r?\n([1-9][0-9]*) ([1-9][0-9]*)\r?\n255\r?\n/', $pgm, $header)) {
            throw new RuntimeException('The rendered first page is not a grayscale image.');
        }
        $width = (int) $header[1];
        $height = (int) $header[2];
        $pixels = substr($pgm, strlen($header[0]));
        if ($width > 3600 || $height > 3600 || strlen($pixels) !== $width * $height) {
            throw new RuntimeException('The rendered first page has invalid dimensions.');
        }

        $image = $this->library->ZXing_ImageView_new($pixels, $width, $height, self::LUMINANCE, $width, 1);
        if ($image === null) {
            throw new RuntimeException('ZXing could not open the rendered page.');
        }
        $barcodes = null;
        try {
            $barcodes = $this->library->ZXing_ReadBarcodes($image, null);
            if ($barcodes === null) {
                throw new RuntimeException('ZXing could not read the rendered page.');
            }
            $codes = [];
            $count = $this->library->ZXing_Barcodes_size($barcodes);
            for ($index = 0; $index < $count; $index++) {
                $barcode = $this->library->ZXing_Barcodes_at($barcodes, $index);
                if ($barcode === null || $this->library->ZXing_Barcode_format($barcode) !== $this->qrFormat) {
                    continue;
                }
                $length = FFI::new('int');
                $text = $this->library->ZXing_Barcode_bytes($barcode, FFI::addr($length));
                if ($text !== null) {
                    try {
                        $codes[] = FFI::string($text, $length->cdata);
                    } finally {
                        $this->library->ZXing_free($text);
                    }
                }
            }
            return $codes;
        } finally {
            if ($barcodes !== null) {
                $this->library->ZXing_Barcodes_delete($barcodes);
            }
            $this->library->ZXing_ImageView_delete($image);
        }
    }
}
