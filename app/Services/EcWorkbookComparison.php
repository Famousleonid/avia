<?php

namespace App\Services;

use App\Models\EcRegisterEntry;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

final class EcWorkbookComparison
{
    private const FIELDS = [
        'form_line' => ['Sec', 'Section'],
        'type' => ['Type'],
        'workorder_number' => ['WO No.', 'WO', 'WO Number', 'Workorder Number', 'Work Order Number'],
        'description' => ['Repair / Modification Part Description', 'Description'],
        'assembly_part_number' => ['End Assy / Part No.', 'Assembly Part No.'],
        'affected_part_number' => ['Affected Part No.', 'Affected Part Number'],
        'applicability' => ['Applicability'],
        'applicability_variant' => ['Applicability Variant'],
        'sent_on' => ['Sent Date', 'Sent on'],
        'approval_number' => ['Approval No.', 'Approval Number'],
        'issue_date' => ['Issue Date'],
        'notes' => ['Notes'],
    ];

    public function __construct(private readonly EcForm120 $form)
    {
    }

    public static function workorderNumber(?string $number): string
    {
        $number = trim((string) $number);

        return preg_match('/^(?:WO?\s*)?(\d+)$/i', $number, $match) ? $match[1] : strtoupper($number);
    }

    public function preview(string $path): Collection
    {
        $reader = IOFactory::createReaderForFile($path, [IOFactory::READER_XLS, IOFactory::READER_XLSX]);
        $reader->setReadDataOnly(true);
        $sheets = $reader->listWorksheetInfo($path);
        $sheet = collect($sheets)->firstWhere('worksheetName', 'Sheet1') ?? ($sheets[0] ?? null);
        if (!$sheet || $sheet['totalRows'] > 20000 || $sheet['totalColumns'] > 80) {
            throw new InvalidArgumentException('Choose a Form #120 worksheet with at most 20,000 rows and 80 columns.');
        }

        $reader->setLoadSheetsOnly($sheet['worksheetName']);
        $book = $reader->load($path);
        try {
            $sheet = $book->getSheet(0);
            [$header, $columns] = $this->headers($sheet);
            $workbookRows = collect();
            $lastRow = $sheet->getHighestDataRow();
            for ($line = $header + 1; $line <= $lastRow; $line++) {
                $type = strtoupper((string) $this->form->cellText($sheet, $columns['type'].$line));
                if (!in_array($type, ['CONC', 'RDA'], true)) {
                    continue;
                }

                $cells = [];
                foreach ($columns as $field => $column) {
                    $address = $column.$line;
                    if ($sheet->getCell($address)->getDataType() !== DataType::TYPE_FORMULA) {
                        $cells[$field] = $this->form->cellText($sheet, $address);
                    }
                }
                $cells['type'] = $type;
                $workbookRows->push(['line' => $line, 'cells' => $cells]);
            }

            return $this->differences($workbookRows);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function headers(Worksheet $sheet): array
    {
        $aliases = [];
        foreach (self::FIELDS as $field => $labels) {
            foreach ($labels as $label) {
                $aliases[$this->headerKey($label)] = $field;
            }
        }

        $width = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        for ($line = 1; $line <= min(25, $sheet->getHighestDataRow()); $line++) {
            $columns = [];
            for ($index = 1; $index <= $width; $index++) {
                $column = Coordinate::stringFromColumnIndex($index);
                $label = $this->headerKey($this->form->cellText($sheet, $column.$line));
                if (isset($aliases[$label])) {
                    $columns[$aliases[$label]] = $column;
                }
            }
            if (isset($columns['form_line'], $columns['type'], $columns['workorder_number'], $columns['affected_part_number'])) {
                return [$line, $columns];
            }
        }

        throw new InvalidArgumentException('Form #120 headers are missing. The worksheet must include Sec, Type, WO No. and Affected Part No.');
    }

    private function headerKey(?string $value): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower((string) $value));
    }

    private function differences(Collection $rows): Collection
    {
        $records = EcRegisterEntry::withTrashed()->visible()->get();
        $entries = $records->groupBy(fn ($entry) => $entry->type.'|'.(int) $entry->form_line);
        $entriesByPart = $records->groupBy(fn ($entry) => implode('|', [
            $entry->type,
            self::workorderNumber($entry->workorder_number),
            strtoupper(trim((string) $entry->affected_part_number)),
        ]));
        $workbookKeys = $rows->countBy(function ($row) {
            return $row['cells']['type'].'|'.(int) ($row['cells']['form_line'] ?? 0);
        });
        $results = collect();

        foreach ($rows as $row) {
            $cells = $row['cells'];
            $sec = (int) ($cells['form_line'] ?? 0);
            $wo = self::workorderNumber($cells['workorder_number'] ?? null);
            $part = strtoupper(trim((string) ($cells['affected_part_number'] ?? '')));
            $key = $cells['type'].'|'.$sec;
            $sameSec = $entries->get($key, collect());
            $active = $sameSec->reject(fn ($entry) => $entry->trashed());
            $exact = $active->filter(fn ($entry) =>
                self::workorderNumber($entry->workorder_number) === $wo
                && strtoupper(trim((string) $entry->affected_part_number)) === $part);

            $confirmedIdentity = $sec > 0 && ctype_digit((string) ($cells['form_line'] ?? ''))
                && ctype_digit($wo) && $part !== '' && $workbookKeys[$key] === 1;
            $base = ['line' => $row['line'], 'sec' => $sec, 'wo' => $wo, 'part' => $part, 'type' => $cells['type']];
            if (!$confirmedIdentity || $exact->count() !== 1) {
                $samePart = $entriesByPart->get(implode('|', [$cells['type'], $wo, $part]), collect());
                $new = $confirmedIdentity && $sameSec->isEmpty() && $samePart->isEmpty();
                $results->push($base + [
                    'status' => $new ? 'New row' : 'Review match',
                    'entry' => null, 'field' => 'Record',
                    'current' => match (true) {
                        $sameSec->isNotEmpty() => 'Sec exists or was used before',
                        $samePart->isNotEmpty() => 'This WO and part already appear in the register',
                        default => null,
                    },
                    'incoming' => $cells['description'] ?? $part,
                ]);
                continue;
            }

            $entry = $exact->first();
            foreach (array_diff_key($cells, array_flip(['form_line', 'type', 'workorder_number', 'affected_part_number'])) as $field => $value) {
                $current = $this->fieldText($entry->$field ?? ($field === 'issue_date' ? $entry->issue_date_text : null), $field);
                $incoming = $this->fieldText($value, $field);
                if ($current !== $incoming) {
                    $results->push($base + [
                        'status' => 'Different value', 'entry' => $entry, 'field' => self::FIELDS[$field][0],
                        'current' => $current, 'incoming' => $incoming,
                    ]);
                }
            }
        }

        return $results;
    }

    private function fieldText(mixed $value, string $field): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('d/M/Y');
        }
        $text = trim((string) $value);
        if (in_array($field, ['sent_on', 'issue_date'], true) && $text !== '') {
            if (is_numeric($text)) {
                return Date::excelToDateTimeObject((float) $text)->format('d/M/Y');
            }
            try {
                return format_project_date(parse_project_date($text)) ?? $text;
            } catch (InvalidArgumentException) {
                return $text;
            }
        }

        return $text !== '' ? $text : null;
    }
}
