<?php

namespace App\Services\Workorders;

use App\Models\WorkorderDispositionReport;
use App\Services\Media\ImageOrientationNormalizer;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class DispositionReportImages
{
    public function __construct(private ImageOrientationNormalizer $orientation)
    {
    }

    public function sections(array $draft, Collection $media, bool $forLayout = false): array
    {
        $number = 0;
        $sections = [];
        foreach (WorkorderDispositionReport::SECTIONS as $key => $label) {
            $section = $draft['sections'][$key];
            foreach ($section['findings'] as &$finding) {
                foreach ($finding['photos'] as &$photo) {
                    if ($photo !== null) {
                        $photo = $this->image($media->get($photo['media_id']), $photo['arrows'], ++$number, $forLayout);
                    }
                }
                unset($photo);
            }
            unset($finding);
            $sections[$label] = $section;
        }

        return $sections;
    }

    private function image(Media $media, array $arrows, int $number, bool $forLayout): array
    {
        $path = $media->getPath();
        $size = is_file($path) ? @getimagesize($path) : false;
        if (! $size || $size[0] * $size[1] > 32_000_000 || ! function_exists('imagecreatefromstring')) {
            $this->unreadable($number);
        }
        $exif = $size[2] === IMAGETYPE_JPEG && function_exists('exif_read_data') ? @exif_read_data($path) : false;
        $orientation = (int) ($exif['Orientation'] ?? 1);
        [$width, $height] = in_array($orientation, [5, 6, 7, 8], true) ? [$size[1], $size[0]] : [$size[0], $size[1]];
        $scale = min(1, 1050 / $width, 780 / $height);
        $width = max(1, (int) round($width * $scale));
        $height = max(1, (int) round($height * $scale));
        $printScale = min(248 / $width, 173.6 / $height);
        $photo = [
            'media_id' => $media->id,
            'number' => $number,
            'width' => round($width * $printScale, 2),
            'height' => round($height * $printScale, 2),
        ];
        if ($forLayout) {
            // The explicit print width and height determine pagination. No photo pixels are needed.
            return $photo;
        }

        $raw = file_get_contents($path);
        $original = $raw !== false ? @imagecreatefromstring($raw) : false;
        unset($raw);
        if ($original === false) {
            $this->unreadable($number);
        }

        $rotated = $this->orientation->applyOrientation($original, $orientation);
        $source = $rotated ?: $original;
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
        unset($rotated, $original, $source);

        $red = imagecolorallocate($image, 235, 25, 39);
        $unit = min($width, $height);
        imagesetthickness($image, max(1, (int) round($unit * 0.006)));
        foreach ($arrows as $arrow) {
            $x1 = (int) round($arrow['x1'] * ($width - 1) / 100);
            $y1 = (int) round($arrow['y1'] * ($height - 1) / 100);
            $x2 = (int) round($arrow['x2'] * ($width - 1) / 100);
            $y2 = (int) round($arrow['y2'] * ($height - 1) / 100);
            $angle = atan2($y2 - $y1, $x2 - $x1);
            $head = min($unit * 0.055, hypot($x2 - $x1, $y2 - $y1));
            $base = $head * cos(0.45);
            imageline($image, $x1, $y1, (int) round($x2 - $base * cos($angle)), (int) round($y2 - $base * sin($angle)), $red);
            imagefilledpolygon($image, [
                $x2, $y2,
                (int) round($x2 - $head * cos($angle - 0.45)), (int) round($y2 - $head * sin($angle - 0.45)),
                (int) round($x2 - $head * cos($angle + 0.45)), (int) round($y2 - $head * sin($angle + 0.45)),
            ], $red);
        }
        $this->numberImage($image, $number, $width, $unit, $red);

        ob_start();
        $converted = imagejpeg($image, null, 87);
        $jpeg = ob_get_clean();
        if (! $converted || ! $jpeg) {
            $this->unreadable($number);
        }
        return $photo + ['src' => 'data:image/jpeg;base64,'.base64_encode($jpeg)];
    }

    private function numberImage(\GdImage $image, int $number, int $width, int $unit, int $red): void
    {
        $label = (string) $number;
        $font = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf');
        $size = max(7, $unit * .052);
        $inset = max(3, (int) round($unit * .025));
        if (function_exists('imagettftext') && is_file($font)) {
            $bounds = imagettfbbox($size, 0, $font, $label);
            if ($bounds !== false) {
                $left = max(0, $width - $inset - $bounds[2]);
                $baseline = $inset - $bounds[7];
                imagettftext($image, $size, 0, $left, $baseline, $red, $font, $label);
                return;
            }
        }
        imagestring($image, 5, max(0, $width - $inset - strlen($label) * imagefontwidth(5)), $inset, $label, $red);
    }

    private function unreadable(int $number): never
    {
        throw ValidationException::withMessages(['photos' => "Photo #$number could not be prepared. Replace it or check the original in Pictures."]);
    }
}
