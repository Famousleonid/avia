<?php

namespace App\Services;

use App\Models\EcRegisterEntry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Exception as XlsReadException;
use PhpOffice\PhpSpreadsheet\Reader\Xls as XlsReader;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Shared\Font;
use PhpOffice\PhpSpreadsheet\Shared\OLERead;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls as XlsWriter;
use RuntimeException;

class EcForm120
{
    public const FIRST_CONCESSION = 11;
    public const CONCESSION_ENTRY_ROWS = 5;
    public const RDA_HEADER = 1661;
    public const RDA_ROWS = 5;
    private const BODY_HEIGHT_TWIPS = 330; // 16.5 points
    private const SAMPLE_FILLS = [
        'FFFF00' => 'ec-sheet-yellow',
        '00B050' => 'ec-sheet-green',
        'FF6600' => 'ec-sheet-orange',
        '00B0F0' => 'ec-sheet-blue',
    ];

    public function load(string $path): Spreadsheet
    {
        $reader = new XlsReader();
        $reader->setLoadSheetsOnly(['Sheet1']);
        $book = $reader->load($path);
        $sheet = $book->getSheetByName('Sheet1');

        if (!$sheet || $this->cellText($sheet, 'B9') !== 'OEM APPROVED CONCESSIONS (RO/RD)'
            || $this->cellText($sheet, 'B'.self::RDA_HEADER) !== 'RDA') {
            $book->disconnectWorksheets();
            throw new RuntimeException('The source does not match the approved Form #120 template.');
        }

        return $book;
    }

    public function render(string $template): string
    {
        return $this->renderForm($template, EcRegisterEntry::query()->visible()->inEntryOrder()->get());
    }

    public function renderRegister(Collection $entries, ?string $template): string
    {
        return $this->renderForm($template && is_readable($template) ? $template : resource_path('templates/ec-form-120.xls'), $entries, true);
    }

    private function renderForm(string $template, Collection $records, bool $register = false): string
    {
        $book = $this->load($template);
        try {
            $sheet = $book->getSheetByName('Sheet1');
            $sampleStyles = $this->sampleStyleIndices($sheet, $records);
            $bodyStyle = $this->rowStyleIndices($sheet, self::FIRST_CONCESSION);
            $draftStyle = $this->rowStyleIndices($sheet, self::RDA_HEADER - 1);
            $entries = $records->groupBy('type');
            $rdaHeader = self::RDA_HEADER;
            $this->clearBody($sheet, self::FIRST_CONCESSION, $rdaHeader - 1);
            $this->clearBody($sheet, $rdaHeader + 1, $rdaHeader + self::RDA_ROWS);

            $concessions = $entries->get('CONC', collect());
            $concessionRows = $concessions->count() + self::CONCESSION_ENTRY_ROWS;
            $capacity = $rdaHeader - self::FIRST_CONCESSION;
            $delta = $concessionRows - $capacity;
            if ($delta < 0) {
                $sheet->removeRow(self::FIRST_CONCESSION + $concessionRows, -$delta);
            } elseif ($delta > 0) {
                $sheet->insertNewRowBefore($rdaHeader, $delta);
            }
            $rdaHeader += $delta;
            $this->writeRows($sheet, self::FIRST_CONCESSION, $concessions, $sampleStyles, $bodyStyle, $register);
            for ($row = $rdaHeader - self::CONCESSION_ENTRY_ROWS; $row < $rdaHeader; $row++) {
                $this->styleRow($sheet, $row, $draftStyle);
            }

            $rdas = $entries->get('RDA', collect());
            $extraRdaRows = max(0, $rdas->count() - self::RDA_ROWS);
            if ($extraRdaRows) {
                $sheet->insertNewRowBefore($rdaHeader + self::RDA_ROWS + 1, $extraRdaRows);
            }
            $this->writeRows($sheet, $rdaHeader + 1, $rdas, $sampleStyles, $bodyStyle, $register);
            $sheet->getPageSetup()->setPrintArea(($register ? 'A1:K' : 'A1:I').(1674 + $delta + $extraRdaRows));
            if ($register) {
                $sheet->setAutoFilter('A10:K'.($rdaHeader - 1));
                $sheet->freezePane('A11', 'A11');
                $sheet->setSelectedCell('A11');
                $this->fitApprovalColumn($sheet, $concessions->count(), $rdaHeader + 1, $rdas->count());
            }

            return $this->writeXls($book, $rdaHeader);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function fitApprovalColumn(Worksheet $sheet, int $concessions, int $firstRda, int $rdas): void
    {
        $default = $sheet->getParent()->getDefaultStyle()->getFont();
        $width = 11;
        foreach ([self::FIRST_CONCESSION => $concessions, $firstRda => $rdas] as $start => $count) {
            for ($row = $start; $row < $start + $count; $row++) {
                $address = 'H'.$row;
                $value = $sheet->getCell($address)->getValue();
                if ($value === null || $value === '') continue;
                $font = $sheet->getStyle($address)->getFont();
                $width = max($width, Font::calculateColumnWidth($font, $value, 0, $default) + 2);
            }
        }
        $sheet->getColumnDimension('H')->setWidth(min(255, $width));
        $sheet->getStyle('H7')->getAlignment()->setWrapText(true);
    }

    private function writeXls(Spreadsheet $book, int $lastRow): string
    {
        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('Could not create a temporary Form #120 file.');
        }
        try {
            $writer = new XlsWriter($book);
            $writer->setPreCalculateFormulas(false);
            foreach (range(self::FIRST_CONCESSION, $lastRow) as $row) {
                $book->getActiveSheet()->getRowDimension($row)->setRowHeight(self::BODY_HEIGHT_TWIPS / 20);
            }
            $writer->save($file);
            rewind($file);
            $contents = stream_get_contents($file);
            $ole = new OLERead();
            $ole->read(stream_get_meta_data($file)['uri']);
            $workbook = $ole->getStream($ole->wrkbook);

            return $this->restoreBodyRowHeights($contents, $workbook, $lastRow);
        } finally {
            fclose($file);
        }
    }

    private function restoreBodyRowHeights(string $contents, string $workbook, int $lastRow): string
    {
        // The XLS writer truncates each explicit height to whole points before encoding it in twips.
        // Amend only the ROW height bytes in its contiguous Workbook stream, leaving all OLE offsets intact.
        $workbookOffset = strpos($contents, $workbook);
        if ($workbookOffset === false) {
            throw new RuntimeException('Could not locate the Form #120 worksheet in the XLS export.');
        }

        $length = strlen($workbook);
        $sheetOffset = null;
        for ($offset = 0; $offset + 4 <= $length;) {
            [$type, $size] = array_values(unpack('v2', $workbook, $offset));
            if ($type === 0x0085 && $size >= 8) { // BoundSheet8, only Sheet1 is loaded.
                $sheetOffset = unpack('V', $workbook, $offset + 4)[1];
                break;
            }
            if ($type === 0x000A) break;
            $offset += 4 + $size;
        }

        $corrected = 0;
        $height = pack('v', self::BODY_HEIGHT_TWIPS);
        for ($offset = $sheetOffset ?? $length; $offset + 4 <= $length;) {
            [$type, $size] = array_values(unpack('v2', $workbook, $offset));
            if ($type === 0x000A) break;
            if ($type === 0x0208 && $size === 16 && $offset + 20 <= $length) { // ROW record.
                $row = unpack('v', $workbook, $offset + 4)[1] + 1;
                if ($row >= self::FIRST_CONCESSION && $row <= $lastRow) {
                    $heightOffset = $workbookOffset + $offset + 10;
                    $contents[$heightOffset] = $height[0];
                    $contents[$heightOffset + 1] = $height[1];
                    $corrected++;
                }
            }
            $offset += 4 + $size;
        }
        if ($corrected !== $lastRow - self::FIRST_CONCESSION + 1) {
            throw new RuntimeException('Could not preserve all Form #120 row heights in the XLS export.');
        }

        return $contents;
    }

    public function cellText(Worksheet $sheet, string $address): ?string
    {
        $cell = $sheet->getCell($address);
        if ($cell->getDataType() === DataType::TYPE_FORMULA) {
            return null;
        }
        $value = $cell->getValue();
        $text = trim($value instanceof RichText ? $value->getPlainText() : (string) $value);

        return $text === '' ? null : $text;
    }

    public function sampleClasses(iterable $entries, ?string $template): array
    {
        if (!$template || !is_readable($template)) {
            return [];
        }

        $sourceRows = [];
        foreach ($entries as $entry) {
            $row = $this->sampleSourceRow($entry);
            if ($row !== null) {
                $sourceRows[$entry->id] = $row;
            }
        }
        $fingerprint = $sourceRows ? hash_file('sha256', $template) : false;
        if (!$fingerprint) {
            return [];
        }

        try {
            $styles = Cache::remember('ec.form120.styles.v1.'.$fingerprint, now()->addWeek(),
                fn () => $this->sampleClassMap($template));
        } catch (RuntimeException|XlsReadException $error) {
            report($error);
            return [];
        }
        return array_map(fn (int $row) => $styles[$row] ?? [], $sourceRows);
    }

    private function sampleClassMap(string $template): array
    {
        $book = $this->load($template);
        try {
            $sheet = $book->getSheetByName('Sheet1');
            $classes = $byStyle = [];
            $columns = range('A', 'K');
            for ($row = self::FIRST_CONCESSION; $row < self::RDA_HEADER; $row++) {
                foreach ($columns as $column) {
                    $styleIndex = $sheet->getCell($column.$row)->getXfIndex();
                    if (!isset($byStyle[$styleIndex])) {
                        $style = $book->getCellXfByIndex($styleIndex);
                        $fill = $style->getFill();
                        $color = $fill->getFillType() === 'solid' ? $fill->getStartColor()->getRGB() : '';
                        $class = self::SAMPLE_FILLS[$color] ?? '';
                        if ($style->getFont()->getColor()->getRGB() === 'FF0000') {
                            $class .= $style->getFont()->getBold() ? ' ec-sheet-red-bold' : ' ec-sheet-red';
                        }
                        $byStyle[$styleIndex] = trim($class);
                    }
                    if ($byStyle[$styleIndex] !== '') {
                        $classes[$row][$column] = $byStyle[$styleIndex];
                    }
                }
            }
            return $classes;
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function sampleSourceRow(EcRegisterEntry $entry): ?int
    {
        $row = $entry->formSourceRow();

        return $row !== null && $row >= self::FIRST_CONCESSION && $row < self::RDA_HEADER ? $row : null;
    }

    private function sampleStyleIndices(Worksheet $sheet, iterable $entries): array
    {
        $styles = [];
        foreach ($entries as $entry) {
            $row = $this->sampleSourceRow($entry);
            if ($row === null) {
                continue;
            }
            $styles[$entry->id] = $this->rowStyleIndices($sheet, $row);
        }

        return $styles;
    }

    private function clearBody(Worksheet $sheet, int $first, int $last): void
    {
        $comments = $sheet->getComments();
        $links = $sheet->getHyperlinkCollection();
        foreach ($sheet->getCellCollection()->getCoordinates() as $address) {
            $row = (int) ltrim($address, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
            if ($row >= $first && $row <= $last) {
                $sheet->getCell($address)->setValue(null);
                unset($comments[$address]);
                if (isset($links[$address])) {
                    $sheet->setHyperlink($address, null);
                }
            }
        }
        $sheet->setComments($comments);
    }

    private function rowStyleIndices(Worksheet $sheet, int $row): array
    {
        $columns = range('A', 'K');

        return array_combine($columns, array_map(fn (string $column) => $sheet->getCell($column.$row)->getXfIndex(), $columns));
    }

    private function styleRow(Worksheet $sheet, int $row, array $styles): void
    {
        foreach ($styles as $column => $styleIndex) {
            $sheet->getCell($column.$row)->setXfIndex($styleIndex);
        }
    }

    private function writeRows(Worksheet $sheet, int $start, iterable $entries, array $sampleStyles, array $bodyStyle, bool $typedDates): void
    {
        $row = $start;
        $number = 0;
        foreach ($entries as $entry) {
            $values = [
                'B' => $entry->type,
                'C' => $entry->description,
                'D' => $entry->assembly_part_number,
                'E' => $entry->affected_part_number,
                'F' => $entry->applicability,
                'G' => $entry->applicability_variant,
                'H' => $entry->approval_number,
                'I' => $typedDates && $entry->issue_date ? $entry->issue_date : (format_project_date($entry->issue_date) ?? $entry->issue_date_text),
                'J' => $entry->workorder_number,
                'K' => $entry->notes,
            ];
            $number++;
            $this->styleRow($sheet, $row, $sampleStyles[$entry->id] ?? $bodyStyle);
            $sheet->setCellValue('A'.$row, $entry->form_line ?? $number);
            foreach ($values as $column => $value) {
                $address = $column.$row;
                if ($value instanceof \DateTimeInterface) {
                    $sheet->setCellValueExplicit($address, Date::PHPToExcel($value), DataType::TYPE_NUMERIC);
                    $sheet->getStyle($address)->getNumberFormat()->setFormatCode('dd/mmm/yyyy');
                } elseif ($value !== null) {
                    $sheet->setCellValueExplicit($address, $value, DataType::TYPE_STRING);
                }
            }
            foreach (array_combine(range('A', 'K'), array_keys(EcRegisterEntry::SHEET_FIELDS)) as $column => $field) {
                $this->applyColors($sheet, $column.$row, $entry->cell_colors[$field] ?? []);
            }
            $row++;
        }
    }

    private function applyColors(Worksheet $sheet, string $address, array $colors): void
    {
        if (!$colors) return;
        $style = $sheet->getStyle($address);
        if (isset($colors['background'])) {
            $style->getFill()->setFillType('solid')->getStartColor()->setRGB(substr($colors['background'], 1));
        }
        if (isset($colors['text'])) {
            $style->getFont()->getColor()->setRGB(substr($colors['text'], 1));
        }
        if (isset($colors['bold'])) {
            $style->getFont()->setBold((bool) $colors['bold']);
        }
    }
}
