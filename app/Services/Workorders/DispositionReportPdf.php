<?php

namespace App\Services\Workorders;

use App\Models\Workorder;
use App\Models\WorkorderDispositionReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as PdfDocument;
use DOMElement;
use Dompdf\Canvas;
use Dompdf\Frame;
use Dompdf\Image\Cache;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class DispositionReportPdf
{
    public function __construct(private DispositionReportImages $images)
    {
    }

    public function render(Workorder $workorder, array $draft, Collection $media, ?array $pagePlan = null): string
    {
        $pdf = $this->document($workorder, $draft, $media, pagePlan: $pagePlan);
        $logoPath = public_path('img/icons/AT_logo-rb.svg');
        $dompdf = $pdf->getDomPDF();
        $pdf->render();
        $dompdf->getCanvas()->page_script(function ($page, $pages, $canvas, $fonts) use ($logoPath) {
            $canvas->image($logoPath, 34, 24, 139, 32.14);
            $font = $fonts->getFont('Helvetica');
            $label = "$page of $pages";
            $left = ($canvas->get_width() - $fonts->getTextWidth($label, $font, 11)) / 2;
            $canvas->text($left, $canvas->get_height() - 37, $label, $font, 11);
        });

        return $pdf->output();
    }

    public function layout(Workorder $workorder, array $draft, Collection $media): array
    {
        $blocks = [];
        $pdf = $this->document($workorder, $draft, $media, $blocks);
        $pdf->render();

        $canvas = $pdf->getDomPDF()->getCanvas();

        return ['pages' => $canvas->get_page_count(), 'width' => $canvas->get_width(), 'height' => $canvas->get_height(), 'blocks' => $blocks];
    }

    private function document(Workorder $workorder, array $draft, Collection $media, ?array &$blocks = null, ?array $pagePlan = null): PdfDocument
    {
        $forLayout = $blocks !== null;
        $keys = array_keys(WorkorderDispositionReport::SECTIONS);
        $sections = $this->images->sections($draft, $media, $forLayout);
        $pictures = [];
        foreach (array_values($sections) as $index => $section) {
            foreach ($section['findings'] as $findingIndex => $finding) {
                if ($photos = array_filter($finding['photos'])) {
                    $pictures[$keys[$index].'-finding-'.$findingIndex.'-photos'] = $photos;
                }
            }
        }

        $pdf = Pdf::loadView('admin.disposition-report.pdf', [
            'workorder' => $workorder,
            'draft' => $draft,
            'sections' => $sections,
            'sectionKeys' => $keys,
            'plannedPages' => $pagePlan === null ? null : $this->plannedPages($pagePlan, $sections, $keys, $pictures),
        ])->setPaper('letter', 'portrait');
        $dompdf = $pdf->getDomPDF();
        $options = $dompdf->getOptions();
        $resolved = [];
        $pagePhotos = [];
        $recordFrame = static function (Frame $frame, Canvas $canvas) use (&$blocks, &$pagePhotos, $forLayout, $pictures): void {
            $node = $frame->get_node();
            if (!$node instanceof DOMElement || !$node->hasAttribute('data-report-block')) {
                return;
            }

            $key = $node->getAttribute('data-report-block');
            if ($node->hasAttribute('data-photo-offset')) {
                $offset = (float) $node->getAttribute('data-photo-offset');
                [$x, $y, $width, $height] = $frame->get_content_box();
                if ($forLayout) {
                    $page = $canvas->get_page_number();
                    $last = array_key_last($blocks[$key] ?? []);
                    if ($last !== null && $blocks[$key][$last]['page'] === $page) {
                        $blocks[$key][$last]['height'] += $height;
                    } else {
                        $blocks[$key][] = ['page' => $page, 'y' => $y, 'offset' => $offset, 'height' => $height, 'width' => $width, 'photos' => $pictures[$key]];
                    }
                    return;
                }
                if (isset($pagePhotos[$key])) {
                    $pagePhotos[$key]['height'] += $height;
                } else {
                    $pagePhotos[$key] = compact('x', 'y', 'width', 'height', 'offset');
                }
            } elseif ($forLayout) {
                [, $y, , $height] = $frame->get_content_box();
                $blocks[$key][] = [
                    'page' => $canvas->get_page_number(),
                    'y' => round($y, 2),
                    'height' => round($height, 2),
                    'text' => $node->hasAttribute('data-report-text') ? $node->textContent : '',
                ];
            }
        };
        $renderPhotos = static function (Frame $frame, Canvas $canvas) use (&$pagePhotos, &$resolved, $pictures, $options): void {
            // The strips allow Dompdf to break inside a pair. Paint one continuous crop per page.
            foreach ($pagePhotos as $key => ['x' => $x, 'y' => $y, 'width' => $width, 'height' => $height, 'offset' => $offset]) {
                $canvas->clipping_rectangle($x, $y, $width, $height);
                foreach ($pictures[$key] as $slot => $photo) {
                    if ($offset >= $photo['height']) {
                        continue;
                    }
                    $path = $resolved[$photo['number']] ??= Cache::resolve_url($photo['src'], '', '', '', $options)[0];
                    $left = $slot === 0 ? $x : $x + $width - $photo['width'];
                    $canvas->image($path, $left, $y - $offset, $photo['width'], $photo['height']);
                }
                $canvas->clipping_end();
            }
            $pagePhotos = [];
        };
        $dompdf->setCallbacks([
            ['event' => 'begin_frame', 'f' => $recordFrame],
            ['event' => 'end_page_render', 'f' => $renderPhotos],
        ]);

        return $pdf;
    }

    private function plannedPages(array $plan, array $sections, array $keys, array $pictures): array
    {
        $allowed = ['header' => ['kind' => 'header'], 'signature' => ['kind' => 'signature']];
        foreach (array_values($sections) as $index => $section) {
            $key = $keys[$index];
            $allowed[$key.'-heading'] = ['kind' => 'heading', 'text' => ($index + 1).'. '.WorkorderDispositionReport::SECTIONS[$key]];
            $allowed[$key.'-notes'] = ['kind' => 'text', 'text' => $section['text']];
            foreach ($section['findings'] as $number => $finding) {
                $prefix = $key.'-finding-'.$number;
                $allowed[$prefix.'-text'] = ['kind' => 'text', 'text' => $finding['text']];
                if (isset($pictures[$prefix.'-photos'])) {
                    $numbers = array_column($pictures[$prefix.'-photos'], 'number');
                    $allowed[$prefix.'-caption'] = ['kind' => 'caption', 'text' => 'Pic. #'.implode(' and ', $numbers).'.'];
                    $allowed[$prefix.'-photos'] = ['kind' => 'photos', 'length' => max(array_column($pictures[$prefix.'-photos'], 'height'))];
                }
            }
        }

        $result = [];
        foreach ($plan as $page) {
            $blocks = [];
            foreach ($page as $entry) {
                $key = $entry['key'];
                if (! isset($allowed[$key])) {
                    throw ValidationException::withMessages(['pages' => 'The report changed while the pages were being arranged. Please try again.']);
                }
                $block = $allowed[$key] + ['key' => $key, 'y' => (float) $entry['y']];
                if ($block['kind'] === 'text') {
                    // Browser selection offsets use UTF-16 code units.
                    $source = mb_convert_encoding($block['text'], 'UTF-16LE', 'UTF-8');
                    $from = (int) ($entry['from'] ?? 0);
                    $to = (int) ($entry['to'] ?? strlen($source) / 2);
                    $block['text'] = mb_convert_encoding(substr($source, $from * 2, max(0, $to - $from) * 2), 'UTF-8', 'UTF-16LE');
                } elseif ($block['kind'] === 'photos') {
                    $offset = min((float) ($entry['from'] ?? 0), $block['length']);
                    $end = min((float) ($entry['to'] ?? $block['length']), $block['length']);
                    $block['offset'] = $offset;
                    $block['height'] = max(0, min($end - $offset, 747 - $block['y']));
                }
                $blocks[] = $block;
            }
            $result[] = $blocks;
        }

        return $result;
    }
}
