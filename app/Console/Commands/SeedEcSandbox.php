<?php

namespace App\Console\Commands;

use App\Models\EcRegisterEntry;
use App\Models\Workorder;
use App\Services\EcForm120;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class SeedEcSandbox extends Command
{
    protected $signature = 'ec:seed-sandbox {source : Path to the original Form #120 XLS}';

    protected $description = 'Load exactly 20 sample rows from Form #120 into a local EC sandbox';

    public function handle(EcForm120 $form): int
    {
        if (!app()->environment('local', 'testing')
            || !in_array(config('database.connections.mysql.host'), ['localhost', '127.0.0.1', '::1'], true)) {
            $this->error('Sandbox samples require a local application and a loopback database.');

            return self::FAILURE;
        }

        $book = $form->load($this->argument('source'));
        try {
            $sheet = $book->getSheetByName('Sheet1');
            $samples = [];
            for ($row = EcForm120::RDA_HEADER - 1; $row >= EcForm120::FIRST_CONCESSION && count($samples) < 20; $row--) {
                $read = fn (string $column) => $form->cellText($sheet, $column.$row);
                $description = $read('C');
                if ($read('B') !== 'CONC' || !$description) {
                    continue;
                }
                $number = $read('J');
                $linked = null;
                if ($number && preg_match('/^(?:WO?\s*)?(\d+)$/i', $number, $match)) {
                    $linked = Workorder::query()->where('number', $match[1])->first();
                }
                $approval = $read('H');
                $date = $read('I');
                try {
                    $date = is_numeric($date) ? Date::excelToDateTimeObject((float) $date)->format('Y-m-d') : parse_project_date($date);
                } catch (\InvalidArgumentException $error) {
                    $date = null;
                }
                $samples[] = [
                    'sample_key' => 'form-120:'.$row,
                    'form_line' => (int) $read('A'),
                    'type' => 'CONC',
                    'description' => $description,
                    'assembly_part_number' => $read('D'),
                    'affected_part_number' => $read('E'),
                    'applicability' => $read('F'),
                    'applicability_variant' => $read('G'),
                    'approval_number' => $approval,
                    'issue_date' => $date,
                    'workorder_number' => $number,
                    'workorder_id' => $linked?->id,
                    'notes' => $read('K'),
                    'status' => match (strtolower($approval ?? '')) {
                        'submitted', 'sent' => 'sent',
                        'denied', 'rejected' => 'rejected',
                        default => $approval && $date ? 'approved' : 'draft',
                    },
                ];
            }
            if (count($samples) !== 20) {
                $this->error('The main sheet did not contain 20 sample records.');

                return self::FAILURE;
            }

            $created = DB::transaction(function () use ($samples): int {
                $created = 0;
                foreach (array_reverse($samples) as $sample) {
                    $entry = EcRegisterEntry::withTrashed()->firstOrCreate(['sample_key' => $sample['sample_key']], $sample);
                    if ($entry->wasRecentlyCreated) {
                        $entry->recordEvent('Imported', ['form_line' => $entry->form_line]);
                        $created++;
                    }
                }

                return $created;
            });
            $this->info("20 Form #120 samples available, {$created} inserted.");

            return self::SUCCESS;
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
