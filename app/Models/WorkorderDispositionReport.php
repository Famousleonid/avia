<?php

namespace App\Models;

use App\Services\Workorders\DispositionReportSource;
use Illuminate\Database\Eloquent\Model;

class WorkorderDispositionReport extends Model
{
    public const MAX_TEXT_LENGTH = 50000;
    public const MAX_TEXT_HEIGHT = 760;
    public const EXPORT_TYPES = ['pdf' => 'application/pdf', 'xls' => 'application/vnd.ms-excel'];

    public const SECTIONS = [
        'introduction' => 'Introduction / Component Information',
        'receiving' => 'Receiving Inspection',
        'disassembly' => 'Disassembly',
        'fits' => 'Fits and Clearances',
        'replacement' => 'Replacement Parts and Pricing',
    ];

    protected $primaryKey = 'workorder_id';
    public $incrementing = false;

    protected $fillable = ['workorder_id', 'revision', 'draft', 'updated_by'];
    protected $casts = ['revision' => 'integer', 'draft' => 'array'];

    public static function enabledFor(Workorder $workorder): bool
    {
        return ! $workorder->is_draft;
    }

    public static function initialDraft(Workorder $workorder): array
    {
        $source = app(DispositionReportSource::class)->forWorkorder($workorder);
        $workorder->loadMissing(['unit', 'instruction', 'customer']);
        $introduction = implode("\n", [
            'Aviatechnik Work Order # W'.$workorder->number,
            'Customer: '.($workorder->customer?->name ?? ''),
            'Work requested: '.($workorder->instruction?->name ?? ''),
            'Manufacturer: '.$source['manufacturer'],
            'Technical data:',
            'Component Maintenance Manual: '.$source['manual'],
            'CSN:',
        ]);
        $missing = $source['missing'] ? "\n- ".implode("\n- ", $source['missing']) : '';
        $disassembly = $source['disassembly'] ? "\n- ".implode("\n- ", $source['disassembly']) : '';
        $fits = $source['fits'] ? "\n- ".implode("\n- ", $source['fits']) : '';
        $sectionText = [
            'introduction' => $introduction,
            'receiving' => "2.1 During receiving inspection:\nCondition on receipt:\nMissing parts:{$missing}\nVisual inspection:\n\n2.2 Preliminary Test:\nResult:",
            'disassembly' => "Disassembly inspection:\nDiscrepancies:{$disassembly}",
            'fits' => "Dimensional inspection:\nFits and clearances findings:{$fits}",
            'replacement' => "Replacement parts:\nPricing:",
        ];
        $sections = [];
        foreach ($sectionText as $key => $text) {
            $sections[$key] = ['text' => $text, 'findings' => []];
        }

        return [
            'component' => mb_substr((string) $workorder->displayDescription(), 0, 160),
            'part_number' => (string) $workorder->unit?->part_number,
            'serial_number' => (string) ($workorder->serial_number ?: $workorder->unit?->serial_number),
            'sections' => $sections,
            'signer' => '',
            'report_date' => '',
        ];
    }

    public static function fileName(Workorder $workorder, string $format): string
    {
        return 'W'.$workorder->number.'-Disposition-Report.'.$format;
    }
}
