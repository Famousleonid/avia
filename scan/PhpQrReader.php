<?php

declare(strict_types=1);

namespace Avia\Scan;

use chillerlan\QRCode\Common\GDLuminanceSource;
use chillerlan\QRCode\Decoder\QRCodeDecoderException;
use chillerlan\QRCode\Detector\QRCodeDetectorException;
use chillerlan\QRCode\QRCode;
use GdImage;
use RuntimeException;

final class PhpQrReader
{
    private const TILE = 960;
    private const STRIDE = 640;

    private QRCode $decoder;

    public function __construct()
    {
        $autoload = __DIR__.'/php-qr/vendor/autoload.php';
        if (! is_file($autoload)) {
            throw new RuntimeException('Install the ScanFolder PHP QR dependency from its Composer lock file.');
        }
        require_once $autoload;
        $this->decoder = new QRCode();
    }

    public function read(string $file, bool $smoothHalftone = false): array
    {
        $page = @imagecreatefrompng($file);
        if (! $page instanceof GdImage) {
            throw new RuntimeException('The rendered PDF page could not be opened.');
        }
        if (! imageistruecolor($page) && ! imagepalettetotruecolor($page)) {
            throw new RuntimeException('The rendered PDF page could not be converted to true color.');
        }
        if ($smoothHalftone) {
            $this->smoothHalftone($page);
        }
        $width = imagesx($page);
        $height = imagesy($page);
        $codes = [];

        // The PHP decoder uses an in-memory matrix. Keep individual regions
        // bounded and overlap them so a small code crossing an edge remains readable.
        $preview = imagescale($page, max(1, (int) round($width * min(1, self::TILE / max($width, $height)))));
        if ($preview instanceof GdImage) {
            $this->readRegion($preview, $codes);
        }
        foreach ($this->offsets($height) as $top) {
            foreach ($this->offsets($width) as $left) {
                $region = imagecrop($page, [
                    'x' => $left, 'y' => $top, 'width' => min($width, self::TILE), 'height' => min($height, self::TILE),
                ]);
                if ($region instanceof GdImage) {
                    $this->readRegion($region, $codes);
                }
            }
        }
        return array_map('strval', array_keys($codes));
    }

    private function smoothHalftone(GdImage $image): void
    {
        // Average the scanner's dot pattern before classifying dark modules.
        imageconvolution($image, [[1, 2, 1], [2, 4, 2], [1, 2, 1]], 16, 0);
        $width = imagesx($image);
        $height = imagesy($image);
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $gray = imagecolorat($image, $x, $y) & 0xff;
                imagesetpixel($image, $x, $y, $gray < 160 ? 0x000000 : 0xffffff);
            }
        }
    }

    private function offsets(int $size): array
    {
        $last = max(0, $size - self::TILE);
        $offsets = range(0, $last, min(self::STRIDE, max(1, $last)));
        if (end($offsets) !== $last) {
            $offsets[] = $last;
        }
        return $offsets;
    }

    private function readRegion(GdImage $region, array &$codes): void
    {
        // A uniformly white region cannot contain a finder pattern.
        if (imagecropauto($region, IMG_CROP_WHITE) === false) {
            return;
        }
        $white = imagecolorallocate($region, 255, 255, 255);
        for ($attempt = 0; $attempt < 16; $attempt++) {
            try {
                // Poppler renders grayscale, so each pixel channel already is its luminance.
                $luminance = new class($region) extends GDLuminanceSource {
                    protected function setLuminancePixels(): void
                    {
                        for ($y = 0; $y < $this->height; $y++) {
                            for ($x = 0; $x < $this->width; $x++) {
                                $this->luminances[] = imagecolorat($this->gdImage, $x, $y) & 0xff;
                            }
                        }
                    }
                };
                $decoded = $this->decoder->readFromSource($luminance);
            } catch (QRCodeDecoderException | QRCodeDetectorException $error) {
                return;
            }
            $codes[$decoded->data] = true;
            if (count($decoded->finderPatterns) !== 3) {
                throw new RuntimeException('Could not resolve all QR positions on the page.');
            }
            // Remove only the three finder patterns, leaving neighboring codes
            // visible for the next pass even if they share a region.
            foreach ($decoded->finderPatterns as $pattern) {
                $x = (int) round($pattern->getX());
                $y = (int) round($pattern->getY());
                $radius = (int) ceil($pattern->getEstimatedModuleSize() * 5);
                imagefilledrectangle($region, $x - $radius, $y - $radius, $x + $radius, $y + $radius, $white);
            }
        }
        throw new RuntimeException('Too many QR patterns on the page.');
    }
}
