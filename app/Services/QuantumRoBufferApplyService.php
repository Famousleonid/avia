<?php

namespace App\Services;

use App\Models\ProcessName;
use App\Models\QuantumRoLine;
use App\Models\StdProcess;
use App\Models\TdrProcess;
use App\Models\Vendor;
use App\Models\WoBushingBatch;
use App\Models\Workorder;
use App\Models\WorkorderStdProcess;
use App\Support\WoBushingProcessColumnKey;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class QuantumRoBufferApplyService
{
    private const DATE_USER_NAME = 'Quantum';
    private const STATUS_APPLIED = 'applied';
    private const STATUS_ECO_FEE = 'ECO FEE';
    private const STATUS_ERROR = 'error';
    private const STATUS_NA = 'N/A';
    private const STATUS_PENDING = 'pending';
    private const STATUS_UNRESOLVED = 'unresolved';
    private const STATUS_WO_NOT_FOUND_OLD = 'WO not found: old';
    private const OLD_WORKORDER_NUMBER_CUTOFF = 107000;
    private const TARGET_STD = 'std';
    private const TARGET_BUSHING_BATCH = 'bushing_batch';
    private const TARGET_TDR = 'tdr';
    private const TARGET_UNSUPPORTED = 'unsupported';

    private array $columnExistsCache = [];

    /** Read-only diagnostic view. Uses exactly the same resolver as the parser. */
    public function inspectMapping(QuantumRoLine $line): array
    {
        $route = $this->routeForLine($line);
        $workorder = $this->findWorkorder($line->wo_number);
        $vendor = $this->findVendor($line->vendor_name);
        $resolved = ['status' => 'unresolved', 'message' => $route['message'] ?? 'No applicable target.'];
        if ($workorder && ! in_array($route['type'], [self::TARGET_UNSUPPORTED, self::STATUS_ECO_FEE], true)) {
            $resolved = $this->findTarget($line, $workorder, $route, $this->processNameCodeMap());
        }
        $targets = ($resolved['status'] ?? '') === 'ok'
            ? collect($resolved['models'] ?? [$resolved['model']]) : collect();
        $current = $targets->map(fn (Model $target) => $this->describeDiagnosticTarget($target))->values();
        $candidates = collect();
        if ($workorder && $route['type'] === self::TARGET_TDR) {
            // Keep unmatched P/N and serial candidates visible: a failed resolution
            // must not hide the actual WO structure that explains the failure.
            $candidates = \App\Models\Tdr::query()->with('component')->where('workorder_id', $workorder->id)->get()
                ->map(fn ($tdr) => ['tdr_id' => $tdr->id, 'part_number' => $tdr->component?->part_number,
                    'serial_number' => $tdr->serial_number,
                    'pn_matches' => $this->normalizePartNumber($tdr->component?->part_number) === $this->normalizePartNumber($line->pn),
                    'processes' => TdrProcess::query()->where('tdrs_id', $tdr->id)->with('processName')->orderBy('id')->get()
                        ->map(fn ($p) => ['id' => $p->id, 'name' => $p->processName?->name,
                            'ref_code' => $p->processName?->code, 'ro' => $p->repair_order,
                            'in_traveler' => (bool) $p->in_traveler,
                            'traveler_group' => $p->in_traveler ? ($p->traveler_group ?: 1) : null])->all()]);
        }
        $snapshots = collect($line->applied_targets ?? []);
        if ($snapshots->isEmpty() && $line->applied_target_table && $line->applied_target_id) {
            $snapshots->push(['table' => $line->applied_target_table, 'id' => $line->applied_target_id, 'values' => []]);
        }
        $previous = $snapshots->map(function (array $snapshot) use ($current): array {
            $table = (string) ($snapshot['table'] ?? '');
            $id = (int) ($snapshot['id'] ?? 0);
            $target = $this->findAppliedTarget($table, $id, false);
            $key = $this->targetKey($table, $id);
            $saved = (array) ($snapshot['values'] ?? []);
            $differences = [];
            if ($target) {
                foreach ($saved as $column => $expected) {
                    $actual = $target->getAttributes()[$column] ?? null;
                    if (! $this->snapshotValueMatches($column, $actual, $expected)) {
                        $differences[] = ['field' => $column, 'saved' => $expected, 'current' => $actual];
                    }
                }
            }
            return ['key' => $key, 'table' => $table, 'id' => $id, 'exists' => $target !== null,
                'still_current_target' => $current->contains('key', $key), 'saved_values' => $saved,
                'current' => $target ? $this->describeDiagnosticTarget($target) : null,
                'differences' => $differences];
        })->values();
        $blockers = $previous->where('still_current_target', false)->filter(fn ($old) =>
            empty($line->applied_targets) || ! in_array($old['table'], ['tdr_processes', 'workorder_std_processes', 'wo_bushing_batches'], true)
            || ($old['exists'] && ($old['saved_values'] === [] || $old['differences'] !== [])))
            ->map(fn ($old) => ['target_key' => $old['key'], 'process' => $old['current']['process'] ?? null,
                'reason' => empty($line->applied_targets) || $old['saved_values'] === [] ? 'No safety snapshot for releasing the previous target.'
                    : ($old['differences'] !== [] ? 'Previous values differ from the saved snapshot; automatic release would discard later changes.' : 'Unsupported previous target table.'),
                'blocking_fields' => $old['differences']])->values()->all();
        $rebind = ['available' => false];
        try {
            $preview = $this->travelerRebindPlan($line, false)['preview'];
            // Never give the agent a write token. The admin opens a fresh UI preview.
            $rebind = ['available' => true, 'release' => $preview['release'], 'apply' => $preview['apply'],
                'vendors' => $preview['vendors']];
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $rebind['reason'] = $e->getMessage();
        }
        return ['route' => $route, 'workorder_found' => (bool) $workorder,
            'workorder_closed' => (bool) $workorder?->done_at, 'vendor_found' => (bool) $vendor,
            'resolution' => ['status' => $resolved['status'], 'message' => $resolved['message'] ?? null],
            'workorder_parts' => $candidates->all(),
            'current_targets' => $current->all(), 'previous_targets' => $previous->all(),
            'removed_target_keys' => $previous->where('still_current_target', false)->pluck('key')->all(),
            'added_target_keys' => $current->whereNotIn('key', $previous->pluck('key'))->pluck('key')->all(),
            'automatic_release_blockers' => $blockers,
            'interpretation' => 'A changed target set alone does NOT block sync. With a resolved current target, automatic_release_blockers explain why the old target cannot safely be released. Other previous-target differences show drift but may not block release.',
            'rebind' => $rebind];
    }

    private function describeDiagnosticTarget(Model $target): array
    {
        $processNameId = $target->process_names_id ?? $target->process_name_id;
        $name = $processNameId ? ProcessName::query()->find($processNameId)?->name : null;
        if ($target instanceof WoBushingBatch) {
            $name = \App\Models\Process::query()->find($target->process_id)?->process_name?->name;
        }
        return ['key' => $this->targetKey($target->getTable(), (int) $target->id),
            'table' => $target->getTable(), 'id' => $target->id, 'process' => $name,
            'tdr_id' => $target instanceof TdrProcess ? $target->tdrs_id : null,
            'part_number' => $target instanceof TdrProcess ? $target->tdr?->component?->part_number : null,
            'serial_number' => $target instanceof TdrProcess ? $target->tdr?->serial_number : null,
            'in_traveler' => $target instanceof TdrProcess ? (bool) $target->in_traveler : null,
            'traveler_group' => $target instanceof TdrProcess && $target->in_traveler ? ($target->traveler_group ?: 1) : null,
            'values' => $this->targetSnapshots(collect([$target]))[0]['values']];
    }

    public function previewTravelerRebind(int $lineId): array
    {
        return DB::transaction(function () use ($lineId): array {
            $line = QuantumRoLine::query()->lockForUpdate()->findOrFail($lineId);
            return $this->travelerRebindPlan($line)['preview'];
        });
    }

    private function savedTravelerLines(\App\Models\Tdr $tdr, int $group, bool $lock = false): Collection
    {
        $tdr->loadMissing('workorder');
        $processIds = TdrProcess::query()->where('tdrs_id', $tdr->id)->pluck('id')->all();
        $lines = QuantumRoLine::query()
            ->whereRaw('UPPER(TRIM(wo_number)) IN (?, ?)', [(string) $tdr->workorder->number, 'W'.$tdr->workorder->number])
            ->whereIn('apply_status', [self::STATUS_UNRESOLVED, self::STATUS_APPLIED, self::STATUS_PENDING])
            ->whereNotNull('applied_targets')->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get();
        return $lines->filter(function ($line) use ($group, $processIds) {
            return $this->travelerGroupFromRef($line->bom_ref) === $group
                && collect($line->applied_targets)->where('table', 'tdr_processes')->pluck('id')->intersect($processIds)->isNotEmpty();
        });
    }

    /** Called inside the grouping transaction, before updating process rows (same lock order as apply). */
    public function queueTravelerMappingReview(\App\Models\Tdr $tdr, int $group): void
    {
        foreach ($this->savedTravelerLines($tdr, $group, true) as $line) {
            // Keep the last successful snapshots intact, even when the user postpones Rebind.
            $line->update(['apply_status' => self::STATUS_PENDING,
                'apply_message' => 'Traveler regrouped; Quantum mapping needs review']);
        }
    }

    /** Check a newly saved Traveler without waiting for the scheduled parser or writing anything. */
    public function travelerRebindSuggestions(\App\Models\Tdr $tdr, int $group): array
    {
        $lines = $this->savedTravelerLines($tdr, $group);
        $suggestions = [];
        $currentIds = TdrProcess::query()->where('tdrs_id', $tdr->id)->where('in_traveler', true)
            ->where(function ($q) use ($group) {
                $q->where('traveler_group', $group);
                if ($group === 1) $q->orWhereNull('traveler_group');
            })->pluck('id');
        foreach ($lines as $line) {
            $oldIds = collect($line->applied_targets)->where('table', 'tdr_processes')->pluck('id');
            // Rebind releases excluded members. Same-membership refresh belongs to normal sync.
            if ($oldIds->diff($currentIds)->isEmpty()) {
                continue;
            }
            $item = ['ro' => $line->ro_number, 'source_uid' => $line->source_uid];
            try {
                $preview = $this->travelerRebindPlan($line, false)['preview'];
                if (collect($preview['apply'])->pluck('id')->diff($currentIds)->isNotEmpty()) {
                    continue;
                }
                $item['url'] = route('vendor-tracking.quantum-lines.rebind', $line);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $item['message'] = $e->getMessage();
            }
            $suggestions[] = $item;
        }
        return $suggestions;
    }

    public function rebindTraveler(int $lineId, string $token, \App\Models\User $actor): void
    {
        abort_unless($actor->roleIs('Admin'), 403);
        DB::transaction(function () use ($lineId, $token, $actor): void {
            $line = QuantumRoLine::query()->lockForUpdate()->findOrFail($lineId);
            $plan = $this->travelerRebindPlan($line);
            abort_unless(hash_equals($plan['preview']['token'], $token), 409,
                'Quantum data or processes changed. Open the preview again.');

            foreach ($plan['release'] as $target) {
                foreach ($this->quantumManagedColumns() as $column) {
                    if ($this->hasColumn($target, $column)) {
                        $target->setAttribute($column, null);
                    }
                }
                $target->save();
            }
            foreach ($plan['targets'] as $target) {
                $this->fillTarget($target, $line, $plan['vendor']);
                $target->save();
            }
            $first = $plan['targets']->first();
            $this->markLine($line, self::STATUS_APPLIED, 'Admin reconciled Traveler targets',
                $first->getTable(), (int) $first->id, false, $this->targetSnapshots($plan['targets']));
            activity('quantum_ro_line')->causedBy($actor)->performedOn($line)
                ->event('traveler_rebound')->withProperties($plan['preview'])
                ->log('Old Quantum targets released and current Traveler applied');
        });
    }

    private function travelerRebindPlan(QuantumRoLine $line, bool $lock = true): array
    {
        // Regrouping queues pending before the scheduled parser detects the conflict.
        // The full snapshot, membership and value guards below remain mandatory.
        abort_unless(in_array($line->apply_status, [self::STATUS_UNRESOLVED, self::STATUS_PENDING], true)
            && $this->travelerGroupFromRef($line->bom_ref) !== null
            && ! empty($line->applied_targets), 422, 'This row has no reviewed Traveler mapping to reconcile.');
        $workorder = $this->findWorkorder($line->wo_number);
        $vendor = $this->findVendor($line->vendor_name);
        abort_unless($workorder && ! $workorder->done_at && $vendor, 422, 'An open workorder and matching vendor are required.');
        $route = $this->routeForLine($line);
        abort_unless($route['type'] === self::TARGET_TDR, 422, 'Only detail-part Travelers can be reconciled.');
        // Serialize with edits to existing process rows, including group membership.
        $all = TdrProcess::query()->whereHas('tdr', fn ($q) => $q->where('workorder_id', $workorder->id))
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $resolved = $this->findTarget($line, $workorder, $route, $this->processNameCodeMap());
        abort_unless($resolved['status'] === 'ok', 422, $resolved['message'] ?? 'Traveler not found.');
        $targets = collect($resolved['models'] ?? [$resolved['model']])->sortBy('id')->values();
        $tdrId = $targets->first()->tdrs_id;
        $release = collect();
        foreach ($line->applied_targets as $snapshot) {
            abort_unless(($snapshot['table'] ?? '') === 'tdr_processes'
                && ! empty($snapshot['values']), 422, 'Previous target has no supported safety snapshot.');
            $old = $all->firstWhere('id', $snapshot['id']);
            abort_unless($old && $old->tdrs_id === $tdrId, 422, 'Previous target is missing or belongs to another component.');
            if (! $targets->contains('id', $old->id)) {
                abort_if($old->in_traveler, 422, 'A previous process now belongs to another Traveler.');
                // Reconcile cleared values only; never erase newly entered business values.
                foreach ($this->quantumManagedColumns() as $column) {
                    if (! $this->hasColumn($old, $column)) {
                        continue;
                    }
                    abort_unless(array_key_exists($column, $snapshot['values']), 422, 'Previous target snapshot is incomplete.');
                    $expected = $snapshot['values'][$column];
                    $current = $old->getAttributes()[$column] ?? null;
                    abort_if($current !== null && $current !== '' && ! $this->snapshotValueMatches($column, $current, $expected),
                        422, "{$old->processName?->name}: {$column} was replaced manually; separate review required.");
                }
                $release->push($old);
            }
        }
        abort_if($release->isEmpty(), 422, 'No previous processes need to be released.');
        foreach ($targets as $target) {
            abort_if(trim((string) $target->repair_order) !== '' && $target->repair_order !== $line->ro_number,
                422, 'A current Traveler process already has another RO.');
            abort_if($target->vendor_id && (int) $target->vendor_id !== (int) $vendor->id,
                422, 'A current Traveler process already has another vendor.');
        }
        $describe = function (Model $target, bool $clear) use ($line, $vendor): array {
            $after = clone $target;
            if ($clear) {
                foreach ($this->quantumManagedColumns() as $column) {
                    if ($this->hasColumn($after, $column)) {
                        $after->setAttribute($column, null);
                    }
                }
            } else {
                $this->fillTarget($after, $line, $vendor);
            }
            return ['id' => $target->id, 'process' => $target->processName?->name,
                'before' => $this->targetSnapshots(collect([$target]))[0]['values'],
                'after' => $this->targetSnapshots(collect([$after]))[0]['values']];
        };
        $preview = ['source_uid' => $line->source_uid, 'source_hash' => $line->source_hash,
            'ro' => $line->ro_number, 'wo' => $line->wo_number, 'pn' => $line->pn,
            'ref' => $line->bom_ref, 'snapshots' => $line->applied_targets,
            'vendors' => Vendor::query()->whereIn('id', $targets->merge($release)->pluck('vendor_id')->push($vendor->id)->filter()->unique())
                ->pluck('name', 'id')->all(),
            'release' => $release->map(fn ($t) => $describe($t, true))->values()->all(),
            'apply' => $targets->map(fn ($t) => $describe($t, false))->values()->all()];
        $preview['token'] = hash_hmac('sha256', json_encode($preview), (string) config('app.key'));
        return compact('preview', 'release', 'targets', 'vendor');
    }

    public function apply(int $limit = 1000, bool $dryRun = false): array
    {
        $stats = [
            'scanned' => 0,
            'applied' => 0,
            'eco_fee' => 0,
            'unchanged' => 0,
            'unresolved' => 0,
            'not_applicable' => 0,
            'errors' => 0,
            'dry_run' => $dryRun,
        ];

        $codeMap = $this->processNameCodeMap();

        $lines = QuantumRoLine::query()
            ->where(function ($query): void {
                $query->whereNull('apply_status')->orWhere('apply_status', '<>', QuantumRoLine::SOURCE_DELETED);
            })
            ->where(function ($query): void {
                $query
                    ->where(function ($withPn): void {
                        $withPn
                            ->whereNotNull('pn')
                            ->where('pn', '<>', '');
                    })
                    ->orWhere(function ($withRef): void {
                        $withRef
                            ->whereNotNull('bom_ref')
                            ->where('bom_ref', '<>', '');
                    });
            })
            ->where(function ($query): void {
                $query
                    ->whereNull('apply_status')
                    ->orWhere('apply_status', '')
                    ->orWhere('apply_status', self::STATUS_PENDING)
                    ->orWhereIn('apply_status', [self::STATUS_UNRESOLVED, self::STATUS_ERROR])
                    ->orWhereColumn('applied_source_hash', '<>', 'source_hash')
                    ->orWhereNull('applied_source_hash')
                    ->orWhere(function ($withoutTargetSnapshot): void {
                        $withoutTargetSnapshot
                            ->where('apply_status', self::STATUS_APPLIED)
                            ->whereNotNull('applied_target_table')
                            ->whereNotNull('applied_target_id')
                            ->whereNull('applied_targets');
                    });
            })
            ->orderBy('source_last_modified')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($lines as $line) {
            $stats['scanned']++;

            try {
                $result = DB::transaction(fn (): array => $this->applyLine(
                    QuantumRoLine::query()->lockForUpdate()->findOrFail($line->id), $codeMap, $dryRun));
                $stats[$result['status']]++;
            } catch (\Throwable $e) {
                $stats['errors']++;
                $this->markLine($line, self::STATUS_ERROR, $e->getMessage(), null, null, $dryRun);
            }
        }

        return $stats;
    }

    private function applyLine(QuantumRoLine $line, Collection $codeMap, bool $dryRun): array
    {
        if ($line->apply_status === QuantumRoLine::SOURCE_DELETED) {
            return ['status' => 'unchanged'];
        }
        $route = $this->routeForLine($line);

        if ($route['type'] === self::STATUS_ECO_FEE) {
            $this->markLine($line, self::STATUS_ECO_FEE, 'ECO FEE row, no avia target needed', null, null, $dryRun);

            return ['status' => 'eco_fee'];
        }

        if ($route['type'] === self::TARGET_UNSUPPORTED) {
            $this->markLine($line, self::STATUS_UNRESOLVED, $route['message'], null, null, $dryRun);

            return ['status' => 'unresolved'];
        }

        $workorder = $this->findWorkorder($line->wo_number);
        if (! $workorder) {
            $status = $this->isOldWorkorderNumber($line->wo_number)
                ? self::STATUS_WO_NOT_FOUND_OLD
                : self::STATUS_NA;
            $message = $status === self::STATUS_WO_NOT_FOUND_OLD
                ? "WO not found: old ({$line->wo_number})"
                : "Workorder not found: {$line->wo_number}";

            $this->markLine($line, $status, $message, null, null, $dryRun);

            return ['status' => 'not_applicable'];
        }

        $vendor = $this->findVendor($line->vendor_name);
        if (! $vendor) {
            $this->markLine($line, self::STATUS_UNRESOLVED, "Vendor not found: {$line->vendor_name}", null, null, $dryRun);

            return ['status' => 'unresolved'];
        }

        $target = $this->findTarget($line, $workorder, $route, $codeMap);

        if ($target['status'] !== 'ok') {
            $this->markLine($line, self::STATUS_UNRESOLVED, $target['message'], null, null, $dryRun);

            return ['status' => 'unresolved'];
        }

        /** @var TdrProcess|WorkorderStdProcess|WoBushingBatch $model */
        $models = collect($target['models'] ?? [$target['model']])->values();
        $model = $models->first();
        $table = $model->getTable();

        $release = $this->releasePreviousTargets($line, $models, $dryRun);
        if ($release['status'] !== 'ok') {
            $this->markLine($line, self::STATUS_UNRESOLVED, $release['message'], null, null, $dryRun);

            return ['status' => 'unresolved'];
        }

        if ($this->isLegacySnapshotBackfill($line)) {
            $baselineConflict = $this->legacySnapshotConflict($models, $line, $vendor);
            if ($baselineConflict !== null) {
                $this->markLine($line, self::STATUS_UNRESOLVED, $baselineConflict, null, null, $dryRun);

                return ['status' => 'unresolved'];
            }

            $this->markLine(
                $line,
                self::STATUS_APPLIED,
                "Recorded Quantum target safety snapshot for {$table}:{$model->getKey()}",
                $table,
                (int) $model->getKey(),
                $dryRun,
                $this->targetSnapshots($models)
            );

            return ['status' => 'unchanged'];
        }

        $before = $models->mapWithKeys(fn (Model $targetModel): array => [
            (int) $targetModel->getKey() => $targetModel->getAttributes(),
        ]);

        foreach ($models as $targetModel) {
            $this->fillTarget($targetModel, $line, $vendor);

            if (! $dryRun && $targetModel->isDirty()) {
                $targetModel->save();
            }
        }

        $changed = $release['released'] !== []
            || $models->contains(fn (Model $targetModel): bool => $targetModel->isDirty()
                || ($before->get((int) $targetModel->getKey()) ?? []) != $targetModel->getAttributes());
        $targetLabel = "{$table}:{$model->getKey()}";
        if ($models->count() > 1) {
            $targetLabel .= ' (' . $models->count() . ' traveler rows)';
        }
        if ($release['released'] !== []) {
            $targetLabel .= '; moved from ' . implode(', ', $release['released']);
        }
        $message = ($changed ? 'Applied' : 'Already current') . " to {$targetLabel}";

        $this->markLine(
            $line,
            self::STATUS_APPLIED,
            $message,
            $table,
            (int) $model->getKey(),
            $dryRun,
            $this->targetSnapshots($models)
        );

        return ['status' => $changed ? 'applied' : 'unchanged'];
    }

    private function processNameCodeMap(): Collection
    {
        return ProcessName::query()
            ->whereNotNull('code')
            ->where('code', '<>', '')
            ->get()
            ->groupBy(fn (ProcessName $processName): string => $this->normalizeCode($processName->code));
    }

    private function routeForLine(QuantumRoLine $line): array
    {
        $pn = trim((string) $line->pn);
        $normalizedPn = $this->normalizeQuantumPn($pn);

        if ($normalizedPn === 'ECOFEE') {
            return [
                'type' => self::STATUS_ECO_FEE,
                'label' => self::STATUS_ECO_FEE,
            ];
        }

        if ($normalizedPn === 'NDT') {
            return [
                'type' => self::TARGET_STD,
                'std_type' => StdProcess::STD_NDT,
                'label' => 'NDT',
            ];
        }

        if ($normalizedPn === 'CAD' || $normalizedPn === 'CADPLATE') {
            return [
                'type' => self::TARGET_STD,
                'std_type' => StdProcess::STD_CAD,
                'label' => 'CAD Plate',
            ];
        }

        $bushingMap = [
            'NDTB' => ['key' => 'ndt', 'label' => 'NDTB'],
            'MACHINING' => ['key' => 'machining', 'label' => 'Machining'],
            'CADB' => ['key' => 'cad', 'label' => 'CADB'],
            'CADPLATEB' => ['key' => 'cad', 'label' => 'CAD Plate B'],
            'ANODIZING' => ['key' => 'anodizing', 'label' => 'Anodizing'],
            'ANODISING' => ['key' => 'anodizing', 'label' => 'Anodizing'],
            'PASSIVATION' => ['key' => 'passivation', 'label' => 'Passivation'],
        ];

        if (isset($bushingMap[$normalizedPn])) {
            return [
                'type' => self::TARGET_BUSHING_BATCH,
                'process_key' => $bushingMap[$normalizedPn]['key'],
                'label' => $bushingMap[$normalizedPn]['label'],
            ];
        }

        if ($this->isDetailPartPn($line)) {
            return [
                'type' => self::TARGET_TDR,
                'label' => $pn,
            ];
        }

        $displayPn = $pn !== '' ? $pn : '--';

        return [
            'type' => self::TARGET_UNSUPPORTED,
            'message' => "Unsupported Quantum PN [{$displayPn}]",
        ];
    }

    private function findWorkorder(?string $woNumber): ?Workorder
    {
        $number = preg_replace('/\D+/', '', (string) $woNumber);

        if ($number === '') {
            return null;
        }

        return Workorder::query()->where('number', (int) $number)->first();
    }

    private function isOldWorkorderNumber(?string $woNumber): bool
    {
        $number = preg_replace('/\D+/', '', (string) $woNumber);

        return $number !== ''
            && (int) $number < self::OLD_WORKORDER_NUMBER_CUTOFF;
    }

    private function findVendor(?string $vendorName): ?Vendor
    {
        $name = trim((string) $vendorName);

        if ($name === '') {
            return null;
        }

        return Vendor::query()
            ->whereRaw('LOWER(TRIM(name)) = LOWER(TRIM(?))', [$name])
            ->first();
    }

    private function findTarget(QuantumRoLine $line, Workorder $workorder, array $route, Collection $codeMap): array
    {
        return match ($route['type']) {
            self::TARGET_STD => $this->findStdTarget($line, $workorder, $route),
            self::TARGET_BUSHING_BATCH => $this->findBushingBatchTarget($line, $workorder, $route),
            self::TARGET_TDR => $this->findTdrTarget($line, $workorder, $codeMap),
            default => [
                'status' => 'unresolved',
                'message' => "Unsupported Quantum PN [{$line->pn}]",
            ],
        };
    }

    private function findStdTarget(QuantumRoLine $line, Workorder $workorder, array $route): array
    {
        $matches = WorkorderStdProcess::query()
            ->where('workorder_id', $workorder->id)
            ->where('std_type', $route['std_type'])
            ->limit(2)
            ->get();

        if ($matches->count() === 1) {
            return ['status' => 'ok', 'model' => $matches->first()];
        }

        if ($matches->count() > 1) {
            return [
                'status' => 'unresolved',
                'message' => "Multiple STD process targets for WO {$line->wo_number}, PN {$route['label']}",
            ];
        }

        return [
            'status' => 'unresolved',
            'message' => "No STD process target for WO {$line->wo_number}, PN {$route['label']}",
        ];
    }

    private function findBushingBatchTarget(QuantumRoLine $line, Workorder $workorder, array $route): array
    {
        $batchNumber = $this->batchNumberFromRef($line->bom_ref);

        if ($batchNumber === null) {
            $ref = trim((string) $line->bom_ref);
            $displayRef = $ref !== '' ? $ref : '--';

            return [
                'status' => 'unresolved',
                'message' => "Bushing REF must be batch B1/B2/... for WO {$line->wo_number}, PN {$route['label']}; got [{$displayRef}]",
            ];
        }

        $batches = WoBushingBatch::query()
            ->where('workorder_id', $workorder->id)
            ->with('process.process_name')
            ->orderBy('id')
            ->get()
            ->filter(fn (WoBushingBatch $batch): bool => $this->bushingBatchProcessKey($batch) === $route['process_key'])
            ->values();

        if ($batches->isEmpty()) {
            return [
                'status' => 'unresolved',
                'message' => "No bushing batches for WO {$line->wo_number}, process {$route['label']}",
            ];
        }

        $labels = app(BushingRouteBatches::class)->labels((int) $workorder->id);
        $target = $batches->contains(fn ($batch) => $batch->route_number || $batch->legacy_number)
            ? $batches->first(fn ($batch) => ($labels[$route['process_key']][$batch->id] ?? null) === 'B'.$batchNumber)
            : (ctype_digit((string) $batchNumber) ? $batches->get((int) $batchNumber - 1) : null);

        if (! $target) {
            return [
                'status' => 'unresolved',
                'message' => "Bushing batch not found: B{$batchNumber} for WO {$line->wo_number}, process {$route['label']}",
            ];
        }

        return ['status' => 'ok', 'model' => $target];
    }

    private function bushingBatchProcessKey(WoBushingBatch $batch): string
    {
        $stored = trim((string) $batch->process_column_key);

        if ($stored !== '') {
            return $stored;
        }

        return WoBushingProcessColumnKey::fromProcess($batch->process);
    }

    private function batchNumberFromRef(?string $ref): ?string
    {
        if (! preg_match('/^B\s*([1-9]\d*(?:\.[1-9]\d*)?)$/i', trim((string) $ref), $matches)) {
            return null;
        }

        return $matches[1];
    }

    private function findTdrTarget(QuantumRoLine $line, Workorder $workorder, Collection $codeMap): array
    {
        $ref = trim((string) $line->bom_ref);

        if ($ref === '') {
            return [
                'status' => 'unresolved',
                'message' => "Missing REF for detail part PN {$line->pn}, WO {$line->wo_number}",
            ];
        }

        $travelerGroup = $this->travelerGroupFromRef($ref);
        if ($travelerGroup !== null) {
            return $this->findTdrTravelerTarget($line, $workorder, $travelerGroup);
        }

        $normalizedCode = $this->normalizeCode($ref);
        $processNames = $codeMap->get($normalizedCode, collect());

        if ($processNames->count() !== 1) {
            $message = $processNames->isEmpty()
                ? "No process_names.code matched REF [{$line->bom_ref}]"
                : "Multiple process_names.code matched REF [{$line->bom_ref}]";

            return [
                'status' => 'unresolved',
                'message' => $message,
            ];
        }

        /** @var ProcessName $processName */
        $processName = $processNames->first();
        $serialNumber = $this->normalizeSerialNumber($line->serial_number);

        $processTdrQuery = TdrProcess::query()
            ->select('tdr_processes.*')
            ->join('tdrs', 'tdrs.id', '=', 'tdr_processes.tdrs_id')
            ->join('components', 'components.id', '=', 'tdrs.component_id')
            ->where('tdrs.workorder_id', $workorder->id)
            ->where('tdr_processes.process_names_id', $processName->id);

        $tdrQuery = (clone $processTdrQuery)
            ->whereRaw(
                "REPLACE(UPPER(TRIM(components.part_number)), ' ', '') = ?",
                [$this->normalizePartNumber($line->pn)]
            );

        $tdrMatches = (clone $tdrQuery)
            ->when($serialNumber !== '', fn ($query) => $query->whereRaw(
                "REPLACE(UPPER(TRIM(tdrs.serial_number)), ' ', '') = ?",
                [$serialNumber]
            ))
            ->orderBy('tdr_processes.sort_order')
            ->orderBy('tdr_processes.id')
            ->get();

        if ($serialNumber !== '' && $tdrMatches->isEmpty()) {
            $fallbackMatches = (clone $tdrQuery)
                ->orderBy('tdr_processes.sort_order')
                ->orderBy('tdr_processes.id')
                ->get();

            if ($conflict = $this->serialMismatch($line, $fallbackMatches)) {
                return $conflict;
            }

            if ($fallbackMatches->count() === 1) {
                $tdrMatches = $fallbackMatches;
            } elseif ($fallbackMatches->count() > 1) {
                return [
                    'status' => 'unresolved',
                    'message' => "Multiple TDR process targets for WO {$line->wo_number}, REF {$line->bom_ref}; Quantum SN {$line->serial_number} matched none",
                ];
            }
        }

        if ($tdrMatches->count() === 1) {
            return ['status' => 'ok', 'model' => $tdrMatches->first()];
        }

        if ($tdrMatches->count() > 1) {
            $resolvedMatch = $this->resolveMultipleTdrTarget($tdrMatches, $line);

            if ($resolvedMatch) {
                return ['status' => 'ok', 'model' => $resolvedMatch];
            }

            return [
                'status' => 'unresolved',
                'message' => "Multiple TDR process targets for WO {$line->wo_number}, REF {$line->bom_ref}",
            ];
        }

        $otherPartNumbers = (clone $processTdrQuery)
            ->select('components.part_number')
            ->distinct()
            ->orderBy('components.part_number')
            ->pluck('components.part_number')
            ->map(fn ($partNumber): string => trim((string) $partNumber))
            ->filter()
            ->unique()
            ->values();

        if ($otherPartNumbers->isNotEmpty()) {
            $tdrPartNumbers = $otherPartNumbers
                ->map(fn (string $partNumber): string => "[{$partNumber}]")
                ->implode(', ');

            return [
                'status' => 'unresolved',
                'message' => "TDR P/N mismatch for WO {$line->wo_number}, REF {$line->bom_ref}, process {$processName->name}: Quantum P/N [{$line->pn}], TDR P/N {$tdrPartNumbers}",
            ];
        }

        $serialContext = $serialNumber !== '' ? ", SN {$line->serial_number}" : '';

        return [
            'status' => 'unresolved',
            'message' => "No TDR process target for WO {$line->wo_number}, REF {$line->bom_ref}, PN {$line->pn}{$serialContext}, process {$processName->name}",
        ];
    }

    private function findTdrTravelerTarget(QuantumRoLine $line, Workorder $workorder, int $travelerGroup): array
    {
        $serialNumber = $this->normalizeSerialNumber($line->serial_number);

        $travelerQuery = TdrProcess::query()
            ->select('tdr_processes.*')
            ->join('tdrs', 'tdrs.id', '=', 'tdr_processes.tdrs_id')
            ->join('components', 'components.id', '=', 'tdrs.component_id')
            ->where('tdrs.workorder_id', $workorder->id)
            ->where('tdr_processes.in_traveler', true)
            ->where(function ($query) use ($travelerGroup): void {
                $query->where('tdr_processes.traveler_group', $travelerGroup);

                if ($travelerGroup === 1) {
                    $query->orWhereNull('tdr_processes.traveler_group');
                }
            })
            ->whereRaw(
                "REPLACE(UPPER(TRIM(components.part_number)), ' ', '') = ?",
                [$this->normalizePartNumber($line->pn)]
            );

        $matches = (clone $travelerQuery)
            ->when($serialNumber !== '', fn ($query) => $query->whereRaw(
                "REPLACE(UPPER(TRIM(tdrs.serial_number)), ' ', '') = ?",
                [$serialNumber]
            ))
            ->orderBy('tdr_processes.sort_order')
            ->orderBy('tdr_processes.id')
            ->get();

        if ($serialNumber !== '' && $matches->isEmpty()) {
            $fallbackMatches = (clone $travelerQuery)
                ->orderBy('tdr_processes.sort_order')
                ->orderBy('tdr_processes.id')
                ->get();
            if ($conflict = $this->serialMismatch($line, $fallbackMatches)) {
                return $conflict;
            }
            $fallbackGroups = $this->groupTravelerMatches($fallbackMatches);

            if ($fallbackGroups->count() === 1) {
                $matches = $fallbackMatches;
            } elseif ($fallbackGroups->count() > 1) {
                return [
                    'status' => 'unresolved',
                    'message' => "Multiple Traveler {$travelerGroup} targets for WO {$line->wo_number}, REF {$line->bom_ref}, PN {$line->pn}; Quantum SN {$line->serial_number} matched none",
                ];
            }
        }

        if ($matches->isEmpty()) {
            $serialContext = $serialNumber !== '' ? ", SN {$line->serial_number}" : '';

            return [
                'status' => 'unresolved',
                'message' => "No Traveler {$travelerGroup} target for WO {$line->wo_number}, REF {$line->bom_ref}, PN {$line->pn}{$serialContext}",
            ];
        }

        $groups = $this->groupTravelerMatches($matches);

        if ($groups->count() === 1) {
            $models = $groups->first()->values();

            return ['status' => 'ok', 'model' => $models->first(), 'models' => $models];
        }

        $resolvedGroup = $this->resolveMultipleTdrTravelerTarget($groups, $line);
        if ($resolvedGroup) {
            $models = $resolvedGroup->values();

            return ['status' => 'ok', 'model' => $models->first(), 'models' => $models];
        }

        return [
            'status' => 'unresolved',
            'message' => "Multiple Traveler {$travelerGroup} targets for WO {$line->wo_number}, REF {$line->bom_ref}, PN {$line->pn}",
        ];
    }

    private function serialMismatch(QuantumRoLine $line, Collection $matches): ?array
    {
        $serials = $matches->loadMissing('tdr')->map(fn (TdrProcess $match) => trim((string) $match->tdr?->serial_number))
            ->filter(fn ($serial) => $this->normalizeSerialNumber($serial) !== '')
            ->unique()->values();

        if ($serials->isEmpty()) {
            return null;
        }

        return [
            'status' => 'unresolved',
            'message' => "TDR S/N mismatch: RO {$line->ro_number}, WO {$line->wo_number}, PN {$line->pn}, REF {$line->bom_ref}. Quantum S/N: {$line->serial_number}; TDR S/N: "
                . $serials->implode(', ') . '. Automatic RO assignment blocked; review serial numbers.',
        ];
    }

    private function groupTravelerMatches(Collection $matches): Collection
    {
        return $matches->groupBy(fn (TdrProcess $match): string => implode(':', [
            (int) $match->tdrs_id,
            (int) ($match->traveler_group ?: 1),
        ]));
    }

    /**
     * @param  Collection<string, Collection<int, TdrProcess>>  $groups
     */
    private function resolveMultipleTdrTravelerTarget(Collection $groups, QuantumRoLine $line): ?Collection
    {
        $lineRo = trim((string) $line->ro_number);
        if ($lineRo !== '') {
            $sameRo = $groups
                ->filter(fn (Collection $group): bool => $group->contains(
                    fn (TdrProcess $match): bool => trim((string) $match->repair_order) === $lineRo
                ))
                ->values();

            if ($sameRo->count() === 1) {
                return $sameRo->first();
            }

            if ($line->returned_date) {
                return null;
            }
        }

        $outDate = $line->out_date ? Carbon::parse($line->out_date)->startOfDay() : null;
        $returnedDate = $line->returned_date ? Carbon::parse($line->returned_date)->startOfDay() : null;

        $dateWindowGroups = $groups
            ->filter(function (Collection $group) use ($outDate, $returnedDate): bool {
                $starts = $group
                    ->map(fn (TdrProcess $match) => $match->date_start ? Carbon::parse($match->date_start)->startOfDay() : null)
                    ->filter();
                $finishes = $group
                    ->map(fn (TdrProcess $match) => $match->date_finish ? Carbon::parse($match->date_finish)->startOfDay() : null)
                    ->filter();

                $earliestStart = $starts->isNotEmpty() ? $starts->sort()->first() : null;
                $latestFinish = $finishes->isNotEmpty() ? $finishes->sortDesc()->first() : null;

                if ($outDate && $latestFinish && $latestFinish->lt($outDate)) {
                    return false;
                }

                if ($returnedDate && $earliestStart && $earliestStart->gt($returnedDate)) {
                    return false;
                }

                return true;
            })
            ->values();

        if ($lineRo !== '') {
            return $dateWindowGroups
                ->first(fn (Collection $group): bool => $group->every(
                    fn (TdrProcess $match): bool => trim((string) $match->repair_order) === ''
                ));
        }

        if ($dateWindowGroups->count() === 1) {
            return $dateWindowGroups->first();
        }

        $openGroups = $dateWindowGroups
            ->filter(fn (Collection $group): bool => ! $group->every(
                fn (TdrProcess $match): bool => ! empty($match->date_finish)
            ))
            ->values();

        if ($openGroups->count() === 1) {
            return $openGroups->first();
        }

        return null;
    }

    private function resolveMultipleTdrTarget(Collection $matches, QuantumRoLine $line): ?TdrProcess
    {
        $lineRo = trim((string) $line->ro_number);
        if ($lineRo !== '') {
            $sameRo = $matches
                ->filter(fn (TdrProcess $match): bool => trim((string) $match->repair_order) === $lineRo)
                ->values();

            if ($sameRo->count() === 1) {
                return $sameRo->first();
            }

            if ($line->returned_date) {
                return null;
            }
        }

        $outDate = $line->out_date ? Carbon::parse($line->out_date)->startOfDay() : null;
        $returnedDate = $line->returned_date ? Carbon::parse($line->returned_date)->startOfDay() : null;

        $dateWindowMatches = $matches
            ->filter(function (TdrProcess $match) use ($outDate, $returnedDate): bool {
                $startDate = $match->date_start ? Carbon::parse($match->date_start)->startOfDay() : null;
                $finishDate = $match->date_finish ? Carbon::parse($match->date_finish)->startOfDay() : null;

                if ($outDate && $finishDate && $finishDate->lt($outDate)) {
                    return false;
                }

                if ($returnedDate && $startDate && $startDate->gt($returnedDate)) {
                    return false;
                }

                return true;
            })
            ->values();

        if ($lineRo !== '') {
            return $dateWindowMatches
                ->filter(fn (TdrProcess $match): bool => trim((string) $match->repair_order) === '')
                ->values()
                ->first();
        }

        if ($dateWindowMatches->count() === 1) {
            return $dateWindowMatches->first();
        }

        $openMatches = $dateWindowMatches
            ->filter(fn (TdrProcess $match): bool => empty($match->date_finish))
            ->values();

        if ($openMatches->count() === 1) {
            return $openMatches->first();
        }

        return null;
    }

    private function fillTarget(Model $model, QuantumRoLine $line, Vendor $vendor): void
    {
        $model->repair_order = $line->ro_number;
        $model->vendor_id = $vendor->id;

        if ($line->out_date) {
            $model->date_start = Carbon::parse($line->out_date)->toDateString();
            $this->setColumnIfExists($model, 'date_start_user_id', null);
            $this->setColumnIfExists($model, 'date_start_user', self::DATE_USER_NAME);
        }

        // Quantum return belongs to this RO_DETAIL row only. An RO may contain
        // several part numbers which return on different dates, so never infer
        // a return date from another line with the same repair order.
        if ($line->returned_date) {
            $model->date_finish = Carbon::parse($line->returned_date)->toDateString();
            $this->setColumnIfExists($model, 'date_finish_user_id', null);
            $this->setColumnIfExists($model, 'date_finish_user', self::DATE_USER_NAME);
        } elseif ($this->isQuantumManagedFinish($model)) {
            // A reapply must also repair a previously imported date when the
            // current source row has no returned date. Never clear a manual date.
            $model->date_finish = null;
            $this->setColumnIfExists($model, 'date_finish_user_id', null);
            $this->setColumnIfExists($model, 'date_finish_user', null);
        }
    }

    private function isLegacySnapshotBackfill(QuantumRoLine $line): bool
    {
        return ($line->applied_targets ?? []) === []
            && trim((string) $line->apply_status) === self::STATUS_APPLIED
            && trim((string) $line->applied_source_hash) !== ''
            && hash_equals((string) $line->applied_source_hash, (string) $line->source_hash);
    }

    /** @param  Collection<int, Model>  $targets */
    private function legacySnapshotConflict(
        Collection $targets,
        QuantumRoLine $line,
        Vendor $vendor
    ): ?string {
        foreach ($targets as $target) {
            $expected = $this->expectedQuantumValues($target, $line, $vendor);
            $changedFields = collect($expected)
                ->filter(fn (mixed $value, string $column): bool => ! $this->snapshotValueMatches(
                    $column,
                    $target->getAttributes()[$column] ?? null,
                    $value
                ))
                ->keys()
                ->values()
                ->all();

            if ($changedFields !== []) {
                $label = $this->targetKey($target->getTable(), (int) $target->getKey());

                return "Cannot record a safety snapshot for legacy Quantum target {$label}: current values differ from source (" . implode(', ', $changedFields) . '); manual review required';
            }
        }

        return null;
    }

    private function expectedQuantumValues(Model $target, QuantumRoLine $line, Vendor $vendor): array
    {
        $startDate = $line->out_date ? Carbon::parse($line->out_date)->toDateString() : null;
        $finishDate = $line->returned_date ? Carbon::parse($line->returned_date)->toDateString() : null;
        $expected = [
            'repair_order' => $line->ro_number,
            'vendor_id' => $vendor->id,
            'date_start' => $startDate,
            'date_finish' => $finishDate,
            'date_start_user_id' => null,
            'date_start_user' => $startDate ? self::DATE_USER_NAME : null,
            'date_finish_user_id' => null,
            'date_finish_user' => $finishDate ? self::DATE_USER_NAME : null,
        ];

        return collect($expected)
            ->filter(fn (mixed $value, string $column): bool => $this->hasColumn($target, $column))
            ->all();
    }

    /**
     * Release values written by this Quantum source row when a changed REF now
     * resolves to another AVIA target. The saved snapshot prevents removal of
     * values that somebody edited manually after the previous apply.
     *
     * @param  Collection<int, Model>  $currentTargets
     * @return array{status: 'ok'|'conflict', message: string, released: list<string>}
     */
    private function releasePreviousTargets(QuantumRoLine $line, Collection $currentTargets, bool $dryRun): array
    {
        $currentKeys = $currentTargets
            ->mapWithKeys(fn (Model $target): array => [
                $this->targetKey($target->getTable(), (int) $target->getKey()) => true,
            ]);
        $previousTargets = collect($line->applied_targets ?? [])->values();

        if ($previousTargets->isEmpty()) {
            $legacyTable = trim((string) $line->applied_target_table);
            $legacyId = (int) $line->applied_target_id;

            if ($legacyTable === '' || $legacyId <= 0) {
                return ['status' => 'ok', 'message' => '', 'released' => []];
            }

            if ($currentKeys->has($this->targetKey($legacyTable, $legacyId))) {
                return ['status' => 'ok', 'message' => '', 'released' => []];
            }

            return [
                'status' => 'conflict',
                'message' => "Quantum target changed for {$line->source_uid}, but the previous {$legacyTable}:{$legacyId} has no safety snapshot; manual review required",
                'released' => [],
            ];
        }

        $toRelease = [];

        foreach ($previousTargets as $snapshot) {
            $table = trim((string) ($snapshot['table'] ?? ''));
            $id = (int) ($snapshot['id'] ?? 0);
            if ($table === '' || $id <= 0 || $currentKeys->has($this->targetKey($table, $id))) {
                continue;
            }

            if (! in_array($table, ['tdr_processes', 'workorder_std_processes', 'wo_bushing_batches'], true)) {
                return [
                    'status' => 'conflict',
                    'message' => "Quantum target changed for {$line->source_uid}, but the previous target table [{$table}] is unsupported; manual review required",
                    'released' => [],
                ];
            }

            $target = $this->findAppliedTarget($table, $id);
            if (! $target) {
                continue;
            }

            $values = is_array($snapshot['values'] ?? null) ? $snapshot['values'] : [];
            if ($values === []) {
                return [
                    'status' => 'conflict',
                    'message' => "Quantum target changed for {$line->source_uid}, but {$table}:{$id} has no value snapshot; manual review required",
                    'released' => [],
                ];
            }

            $changedFields = collect($values)
                ->filter(fn (mixed $expected, string $column): bool => ! $this->snapshotValueMatches(
                    $column,
                    $target->getAttributes()[$column] ?? null,
                    $expected
                ))
                ->keys()
                ->values()
                ->all();

            if ($changedFields !== []) {
                return [
                    'status' => 'conflict',
                    'message' => "Quantum target changed for {$line->source_uid}, but {$table}:{$id} was edited after the previous apply (" . implode(', ', $changedFields) . '); manual review required',
                    'released' => [],
                ];
            }

            $toRelease[] = ['model' => $target, 'values' => $values];
        }

        $released = [];
        foreach ($toRelease as $item) {
            /** @var Model $target */
            $target = $item['model'];
            foreach (array_keys($item['values']) as $column) {
                $target->setAttribute($column, null);
            }

            if (! $dryRun && $target->isDirty()) {
                $target->save();
            }

            $released[] = $this->targetKey($target->getTable(), (int) $target->getKey());
        }

        return ['status' => 'ok', 'message' => '', 'released' => $released];
    }

    private function findAppliedTarget(string $table, int $id, bool $lock = true): ?Model
    {
        $modelClass = match ($table) {
            'tdr_processes' => TdrProcess::class,
            'workorder_std_processes' => WorkorderStdProcess::class,
            'wo_bushing_batches' => WoBushingBatch::class,
            default => null,
        };

        return $modelClass ? $modelClass::query()->when($lock, fn ($q) => $q->lockForUpdate())->find($id) : null;
    }

    /** @param  Collection<int, Model>  $targets */
    private function targetSnapshots(Collection $targets): array
    {
        return $targets
            ->map(fn (Model $target): array => [
                'table' => $target->getTable(),
                'id' => (int) $target->getKey(),
                'values' => collect($this->quantumManagedColumns())
                    ->filter(fn (string $column): bool => $this->hasColumn($target, $column))
                    ->mapWithKeys(fn (string $column): array => [
                        $column => $target->getAttributes()[$column] ?? null,
                    ])
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /** @return list<string> */
    private function quantumManagedColumns(): array
    {
        return [
            'repair_order',
            'vendor_id',
            'date_start',
            'date_finish',
            'date_start_user_id',
            'date_start_user',
            'date_finish_user_id',
            'date_finish_user',
        ];
    }

    private function snapshotValueMatches(string $column, mixed $actual, mixed $expected): bool
    {
        if ($actual === null || $expected === null) {
            return $actual === null && $expected === null;
        }

        if (in_array($column, ['date_start', 'date_finish'], true)) {
            return Carbon::parse($actual)->toDateString() === Carbon::parse($expected)->toDateString();
        }

        return (string) $actual === (string) $expected;
    }

    private function targetKey(string $table, int $id): string
    {
        return "{$table}:{$id}";
    }

    private function setColumnIfExists(Model $model, string $column, mixed $value): void
    {
        if ($this->hasColumn($model, $column)) {
            $model->{$column} = $value;
        }
    }

    private function hasColumn(Model $model, string $column): bool
    {
        $table = $model->getTable();
        $connectionName = $model->getConnectionName() ?: 'default';
        $cacheKey = "{$connectionName}.{$table}.{$column}";

        if (! array_key_exists($cacheKey, $this->columnExistsCache)) {
            $this->columnExistsCache[$cacheKey] = $model
                ->getConnection()
                ->getSchemaBuilder()
                ->hasColumn($table, $column);
        }

        return $this->columnExistsCache[$cacheKey];
    }

    private function isQuantumManagedFinish(Model $model): bool
    {
        return $this->hasColumn($model, 'date_finish_user')
            && trim((string) $model->getAttribute('date_finish_user')) === self::DATE_USER_NAME;
    }

    private function markLine(
        QuantumRoLine $line,
        string $status,
        string $message,
        ?string $targetTable,
        ?int $targetId,
        bool $dryRun,
        ?array $appliedTargets = null
    ): void {
        if ($dryRun) {
            return;
        }

        $attributes = [
            'apply_status' => $status,
            'apply_message' => mb_substr($message, 0, 5000),
            'applied_source_hash' => $line->source_hash,
            'applied_at' => now(),
        ];

        // Keep the last successful target on unresolved/error states. Without
        // it a later valid REF cannot safely release the previously filled row.
        if ($targetTable !== null && $targetId !== null) {
            $attributes['applied_target_table'] = $targetTable;
            $attributes['applied_target_id'] = $targetId;
            $attributes['applied_targets'] = $appliedTargets ?? [];
        }

        $line->forceFill($attributes)->save();
    }

    private function isDetailPartPn(QuantumRoLine $line): bool
    {
        $pn = trim((string) $line->pn);

        return $pn !== ''
            && ((string) $line->class === 'DETAIL_PART' || preg_match('/\d/', $pn) === 1);
    }

    private function travelerGroupFromRef(?string $ref): ?int
    {
        $normalized = $this->normalizeCode($ref);

        if (! preg_match('/^T(\d*)$/', $normalized, $matches)) {
            return null;
        }

        $group = ($matches[1] ?? '') === '' ? 1 : (int) $matches[1];

        return $group > 0 ? $group : null;
    }

    private function normalizeCode(?string $value): string
    {
        return (string) preg_replace('/\s+/', '', strtoupper(trim((string) $value)));
    }

    private function normalizeSerialNumber(?string $value): string
    {
        return (string) preg_replace('/\s+/', '', strtoupper(trim((string) $value)));
    }

    private function normalizePartNumber(?string $value): string
    {
        return str_replace(' ', '', strtoupper(trim((string) $value)));
    }

    private function normalizeQuantumPn(?string $value): string
    {
        return (string) preg_replace('/[\s_-]+/', '', strtoupper(trim((string) $value)));
    }
}
