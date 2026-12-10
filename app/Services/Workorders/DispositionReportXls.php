<?php

namespace App\Services\Workorders;

use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\MemoryDrawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;

class DispositionReportXls
{
    public function __construct(private DispositionReportImages $images)
    {
    }

    public function render(array $draft, Collection $media): string
    {
        $book = new Spreadsheet();
        $book->getDefaultStyle()->getFont()->setName('Times New Roman')->setSize(11);
        $sheet = $book->getActiveSheet()->setTitle('Disposition Report');
        $sheet->setShowGridlines(false);
        $sheet->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_LETTER)
            ->setOrientation(PageSetup::ORIENTATION_PORTRAIT)->setFitToWidth(1)->setFitToHeight(0);
        foreach (range('A', 'D') as $column) {
            $sheet->getColumnDimension($column)->setWidth(26);
        }

        $title = $draft['component'] ? 'Disposition of the '.$draft['component'] : 'Disposition Report';
        $row = $this->text($sheet, 1, $title, 24);
        $row = $this->text($sheet, $row, 'P/N '.$draft['part_number'].'    S/N '.$draft['serial_number'], 24);
        $sheet->getStyle('A1:D2')->getFont()->setBold(true)->setSize(17);
        $sheet->getStyle('A1:D2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sectionNumber = 0;
        foreach ($this->images->sections($draft, $media) as $heading => $section) {
            $headerRow = $row;
            $row = $this->text($sheet, $row, ++$sectionNumber.'. '.$heading, 22);
            $sheet->getStyle("A{$headerRow}:D{$headerRow}")->getFill()->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setRGB('E8EFF6');
            $sheet->getStyle("A{$headerRow}")->getFont()->setBold(true);
            $row = $this->text($sheet, $row, $section['text'], ($section['text_height'] ?? 0) * .75);
            foreach ($section['findings'] as $finding) {
                $numbers = array_column($finding['photos'], 'number');
                $caption = $finding['text'];
                if ($numbers) {
                    $caption .= ($caption === '' ? '' : ' ').'Pic. #'.implode(' and ', $numbers).'.';
                }
                $row = $this->text($sheet, $row, $caption, ($finding['text_height'] ?? 0) * .75);
                if ($numbers) {
                    $this->placePictures($sheet, $row++, $finding['photos']);
                }
            }
            $row++;
        }
        $this->text($sheet, $row, 'Director of Maintenance: '.$draft['signer']."\nDate: ".
            ($draft['report_date'] ? format_project_date($draft['report_date']) : ''));

        ob_start();
        try {
            (new Xls($book))->save('php://output');

            return ob_get_contents();
        } finally {
            ob_end_clean();
            $book->disconnectWorksheets();
        }
    }

    private function text(Worksheet $sheet, int $row, string $text, float $minimumHeight = 0): int
    {
        if ($text === '' && $minimumHeight === 0.0) {
            return $row;
        }
        $lines = preg_split('/\R/u', $text);
        $block = [];
        $lineCount = 0;
        $usedHeight = 0;
        foreach ($lines as $line) {
            // Keep merged rows below Excel's height limit and retain authored breaks.
            foreach (mb_str_split($line === '' ? ' ' : $line, 650) as $piece) {
                $wrapped = max(1, (int) ceil(mb_strwidth($piece) / 95));
                if ($lineCount + $wrapped > 16 && $block) {
                    $height = 15 * $lineCount + 3;
                    $this->textRow($sheet, $row++, implode("\n", $block), $height);
                    $usedHeight += $height;
                    $block = [];
                    $lineCount = 0;
                }
                $block[] = $piece;
                $lineCount += $wrapped;
            }
        }
        $height = max(15 * $lineCount + 3, $minimumHeight - $usedHeight);
        $this->textRow($sheet, $row++, implode("\n", $block), min(400, $height));
        if ($height > 400) {
            $sheet->getRowDimension($row++)->setRowHeight($height - 400);
        }

        return $row;
    }

    private function textRow(Worksheet $sheet, int $row, string $text, float $height): void
    {
        $sheet->mergeCells("A{$row}:D{$row}");
        $sheet->setCellValueExplicit("A{$row}", $text, DataType::TYPE_STRING);
        $sheet->getStyle("A{$row}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        $sheet->getRowDimension($row)->setRowHeight($height);
    }

    private function placePictures(Worksheet $sheet, int $row, array $photos): void
    {
        $height = 0;
        foreach ($photos as $slot => $photo) {
            if (!$photo) {
                continue;
            }
            $image = imagecreatefromstring(base64_decode(substr($photo['src'], strlen('data:image/jpeg;base64,'))));
            $drawing = new MemoryDrawing();
            $drawing->setName('Photo '.$photo['number'])->setImageResource($image)
                ->setMimeType(MemoryDrawing::MIMETYPE_JPEG)->setRenderingFunction(MemoryDrawing::RENDERING_JPEG)
                ->setCoordinates(($slot === 0 ? 'A' : 'C').$row)->setOffsetX(4)->setOffsetY(4)
                ->setHeight((int) round($photo['height'] / .75))->setWorksheet($sheet);
            $height = max($height, $photo['height']);
        }
        $sheet->getRowDimension($row)->setRowHeight($height + 7);
    }
}
