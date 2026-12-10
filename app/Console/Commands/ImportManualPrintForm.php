<?php

namespace App\Console\Commands;

use App\Models\Manual;
use App\Services\ManualPrintForms;
use Illuminate\Console\Command;

class ImportManualPrintForm extends Command
{
    protected $signature = 'manual:import-print-form {manual} {kind} {pdf}
        {--workbook=} {--sheet=} {--manual-number=} {--lib=}
        {--apply : Install the reviewed export locally} {--replace : Allow a reviewed replacement}';
    protected $description = 'Prepare/install a reviewed Disassembly or Assembly PDF exported from XLS/XLSX';

    public function handle(ManualPrintForms $forms): int
    {
        if (app()->environment('production')) {
            $this->error('Prepare forms locally; production deployment is manual.');
            return self::FAILURE;
        }
        try {
            $manual = Manual::findOrFail($this->argument('manual'));
            if ((string) $manual->number !== $this->option('manual-number') || (string) $manual->lib !== $this->option('lib')) {
                throw new \InvalidArgumentException('Confirm the exact --manual-number and --lib of the target manual.');
            }
            $kind = $this->argument('kind');
            $pdf = $this->argument('pdf');
            $manifest = $forms->prepare($manual, $kind, $pdf, (string) $this->option('workbook'), (string) $this->option('sheet'));
            $this->line(json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            if ($this->option('apply')) {
                $forms->install($manual, $kind, $pdf, $manifest, (bool) $this->option('replace'));
                $this->info('Installed locally. Include /resources in the manual deployment.');
            } else {
                $this->info('Dry run only. Review every PDF page against the source before --apply.');
            }
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }
}
