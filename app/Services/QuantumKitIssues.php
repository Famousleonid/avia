<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class QuantumKitIssues
{
    public function path(): string
    {
        return storage_path('app/quantum/kit-issues.json');
    }

    private function read(): array
    {
        return is_file($this->path())
            ? json_decode(file_get_contents($this->path()), true, 512, JSON_THROW_ON_ERROR)
            : ['exported_at' => null, 'workorders' => []];
    }

    public function import(array $payload): void
    {
        $payload = Validator::make($payload, [
            'version' => 'required|in:1', 'exported_at' => 'required|date',
            'wo_count' => 'required|integer|min:1|max:10000', 'part_count' => 'required|integer|min:1|max:200000',
            'workorders' => 'required|array|min:1|max:10000',
            'reserved' => 'sometimes|array|max:10000', 'reserved_count' => 'sometimes|integer|min:0|max:200000',
            'manufacturer_alternates' => 'sometimes|array|max:200000',
            'purchases' => 'sometimes|array|max:10000', 'purchase_count' => 'sometimes|integer|min:0|max:200000',
        ])->validate();
        $partCount = 0;
        foreach ($payload['workorders'] as $wo => $parts) {
            if (!preg_match('/^W[0-9]{1,20}$/D', (string) $wo) || !is_array($parts)) {
                throw ValidationException::withMessages(['workorders' => 'Invalid Quantum workorder.']);
            }
            $partCount += count($parts);
            foreach ($parts as $pn => $issued) {
                $pn = (string) $pn;
                if ($pn === '' || mb_strlen($pn) > 255 || $pn !== self::partNumber($pn)
                    || !is_numeric($issued) || !is_finite((float) $issued) || $issued < 0) {
                    throw ValidationException::withMessages(['workorders' => 'Invalid Quantum part quantity.']);
                }
            }
        }
        if (count($payload['workorders']) !== (int) $payload['wo_count'] || $partCount !== (int) $payload['part_count']) {
            throw ValidationException::withMessages(['workorders' => 'Incomplete KIT issue snapshot.']);
        }
        if (array_key_exists('reserved', $payload)) {
            $this->validateReservations($payload);
        }
        if (array_key_exists('purchases', $payload)) {
            $this->validatePurchases($payload);
        }

        File::ensureDirectoryExists(dirname($this->path()));
        $lock = fopen($this->path().'.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock KIT issue snapshot.');
        }
        try {
            $previous = $this->read();
            $time = CarbonImmutable::parse($payload['exported_at']);
            if ($time->isAfter(CarbonImmutable::now()->addMinutes(5))
                || ($previous['exported_at'] && $time->isBefore(CarbonImmutable::parse($previous['exported_at'])))) {
                throw ValidationException::withMessages(['exported_at' => 'Stale or future KIT issue snapshot.']);
            }
            File::replace($this->path(), json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function validateReservations(array $payload): void
    {
        $count = 0;
        foreach ($payload['reserved'] as $wo => $parts) {
            if (!isset($payload['workorders'][$wo]) || !is_array($parts)) {
                throw ValidationException::withMessages(['reserved' => 'Unknown workorder in reserve snapshot.']);
            }
            foreach ($parts as $pn => $qty) {
                if (!array_key_exists($pn, $payload['workorders'][$wo]) || !is_numeric($qty) || !is_finite((float) $qty) || $qty <= 0) {
                    throw ValidationException::withMessages(['reserved' => 'Invalid Quantum reserve quantity.']);
                }
                $count++;
            }
        }
        if ($count !== (int) ($payload['reserved_count'] ?? -1)) {
            throw ValidationException::withMessages(['reserved' => 'Incomplete reserve snapshot.']);
        }
        foreach ($payload['manufacturer_alternates'] ?? [] as $pn => $alternates) {
            if (!is_array($alternates) || !array_is_list($alternates)) {
                throw ValidationException::withMessages(['manufacturer_alternates' => 'Invalid Quantum alternate list.']);
            }
            foreach ($alternates as $alternate) {
                if (!is_string($alternate) || $alternate === '' || mb_strlen($alternate) > 255 || $alternate !== self::partNumber($alternate)) {
                    throw ValidationException::withMessages(['manufacturer_alternates' => 'Invalid Quantum alternate P/N.']);
                }
            }
        }
    }

    public function forParts(string $number, Collection $parts): array
    {
        $snapshot = $this->read();
        $wo = $this->workorderNumber($number);
        return [
            'reserves' => $this->reserves($number, $parts, $snapshot),
            'reserve_exported_at' => isset($snapshot['reserved']) ? $snapshot['exported_at'] : null,
            'purchase_orders' => isset($snapshot['purchases'], $snapshot['workorders'][$wo])
                ? ($snapshot['purchases'][$wo] ?? []) : null,
        ];
    }

    public static function reserveProgress(Collection $parts, array $reserves): array
    {
        $required = 0;
        $covered = null;
        foreach ($parts as $key => $part) {
            $qty = max(0, (int) $part->qty);
            $required += $qty;
            if ($qty > 0 && isset($reserves[$key])) {
                // Excess reserve for one part cannot cover another part's requirement.
                $covered = ($covered ?? 0) + min($qty, $reserves[$key]['qty']);
            }
        }

        return ['total' => $required, 'covered' => $required > 0 ? $covered : 0];
    }

    private function validatePurchases(array $payload): void
    {
        $count = 0;
        foreach ($payload['purchases'] as $wo => $lines) {
            if (!isset($payload['workorders'][$wo]) || !is_array($lines) || !array_is_list($lines)) {
                throw ValidationException::withMessages(['purchases' => 'Invalid purchase workorder.']);
            }
            foreach ($lines as $line) {
                if (!is_array($line) || !array_is_list($line) || count($line) !== 5) {
                    throw ValidationException::withMessages(['purchases' => 'Invalid purchase line.']);
                }
                [$pn, $po, $ordered, $received, $delivery] = $line;
                if (!is_string($pn) || $pn === '' || mb_strlen($pn) > 255 || $pn !== self::partNumber($pn)
                    || !is_string($po) || $po === '' || mb_strlen($po) > 100
                    || !is_numeric($ordered) || !is_finite((float) $ordered)
                    || !is_numeric($received) || !is_finite((float) $received)
                    || ($delivery !== null && !$this->validDeliveryDate($delivery))) {
                    throw ValidationException::withMessages(['purchases' => 'Invalid purchase values.']);
                }
                $count++;
            }
        }
        if ($count !== (int) ($payload['purchase_count'] ?? -1)) {
            throw ValidationException::withMessages(['purchases' => 'Incomplete purchase snapshot.']);
        }
    }

    private function validDeliveryDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    public function progress(string $woNumber, Collection $kitRows, ?array $snapshot = null): ?array
    {
        $rows = $kitRows->filter(fn ($row) => (int) $row->qty > 0);
        if ($rows->isEmpty()) {
            return null;
        }

        $snapshot ??= $this->read();
        $wo = $this->workorderNumber($woNumber);
        $quantum = $snapshot['workorders'][$wo] ?? null;
        $available = $quantum ?? [];
        $requirements = $this->requirements($rows);

        // Match definite P/Ns first, and spend every Quantum quantity only once across the KIT.
        $details = [];
        foreach ($requirements->sortBy(fn ($entry) => $entry['options']->count()) as $key => $entry) {
            ['row' => $row, 'options' => $options] = $entry;
            $required = (int) $row->qty;
            $unallocated = max(0, $required - $options->sum());
            $issued = 0.0;
            $matched = false;
            $missingAllocation = false;
            foreach ($options->sortBy(fn ($limit) => $limit === null ? 1 : 0) as $pn => $limit) {
                $maximum = $limit ?? $unallocated;
                if ($maximum <= 0) {
                    continue;
                }
                if (!array_key_exists($pn, $available)) {
                    $missingAllocation = $missingAllocation || $limit !== null;
                    continue;
                }
                $matched = true;
                $quantity = max(0, min((float) $available[$pn], $maximum, $required - $issued));
                $issued += $quantity;
                $available[$pn] -= $quantity;
                if ($limit === null) {
                    $unallocated -= $quantity;
                }
            }
            $details[$key] = [
                'pn' => $options->keys()->implode(' / '), 'ipl' => $row->component->ipl_num,
                'required' => $required, 'issued' => $matched ? $issued : null,
                'remaining' => $required - $issued, 'partial_match' => $matched && $missingAllocation,
            ];
        }
        ksort($details);
        $required = array_sum(array_column($details, 'required'));
        $issued = array_sum(array_column($details, 'issued'));

        return [
            'required' => $required, 'issued' => $issued,
            'percent' => $issued < $required ? min(99.9, round(100 * $issued / $required, 1)) : 100,
            'available' => $quantum !== null, 'exported_at' => $snapshot['exported_at'],
            'unmatched' => count(array_filter($details, fn ($row) => $row['issued'] === null)),
            'rows' => $details,
        ];
    }

    private function requirements(Collection $rows): Collection
    {
        return $rows->map(function ($row) {
            $configured = collect($row->options ?? []);
            $numbers = $configured->reject(fn ($option) => !empty($option['crossed_out']))
                ->groupBy(fn ($option) => self::partNumber((string) ($option['part_number'] ?? '')))
                ->forget('');
            $options = $numbers->map(fn ($options) => $options->contains(fn ($option) => !isset($option['qty']))
                ? null : $options->sum('qty'));
            if ($configured->isEmpty() && $row->component->part_number) {
                $options->put(self::partNumber($row->component->part_number), null);
            }
            return ['row' => $row, 'options' => $options];
        });
    }

    private function reserves(string $number, Collection $parts, array $snapshot): array
    {
        $wo = $this->workorderNumber($number);
        $workorderParts = $snapshot['workorders'][$wo] ?? null;
        if (!isset($snapshot['reserved']) || $workorderParts === null) {
            return [];
        }

        $remaining = $snapshot['reserved'][$wo] ?? [];
        $requirements = $this->requirements($parts)->map(function ($entry) {
            $entry['options'] = $entry['options']->filter(fn ($qty) => $qty === null || $qty > 0);
            return $entry;
        });
        $exact = $requirements->map(fn ($entry) => $entry['options']->intersectByKeys($workorderParts));
        $hyphenIndex = collect(array_keys($workorderParts))
            ->groupBy(fn ($pn) => str_replace('-', '', (string) $pn));
        $matched = $requirements->map(function ($entry) use ($workorderParts, $hyphenIndex) {
            $options = collect();
            foreach ($entry['options'] as $pn => $limit) {
                $source = $pn;
                if (!array_key_exists($source, $workorderParts)) {
                    $candidates = $hyphenIndex->get(str_replace('-', '', (string) $pn), collect());
                    // Do not guess between different Quantum records sharing the same spelling without hyphens.
                    if ($candidates->count() !== 1) continue;
                    $source = $candidates->first();
                }
                if ($options->has($source)) {
                    $previous = $options->get($source);
                    $limit = $previous === null || $limit === null ? null : $previous + $limit;
                }
                $options->put($source, $limit);
            }
            return $options;
        });
        $matchedUsage = $matched->flatMap(fn ($options) => $options->keys())->countBy();

        // An alternate only fills an unmatched row when the association is unique on this WO.
        $candidates = [];
        foreach (array_keys($remaining) as $pn) {
            if ($matchedUsage->has($pn)) continue;
            foreach ($snapshot['manufacturer_alternates'][$pn] ?? [] as $alternate) {
                $candidates[$alternate][] = $pn;
            }
        }
        $fallback = $requirements->map(function ($entry, $key) use ($matched, $candidates) {
            if ($matched[$key]->isNotEmpty()) return [];
            return $entry['options']->keys()->flatMap(fn ($pn) => $candidates[$pn] ?? [])->unique()->values()->all();
        });
        $fallbackUsage = $fallback->flatten()->countBy();

        $result = [];
        foreach ($requirements->sortBy(fn ($entry, $key) => $exact[$key]->isEmpty() ? 1 : 0) as $key => $entry) {
            $chosen = $matched[$key];
            if ($chosen->isEmpty() && count($fallback[$key]) === 1 && $fallbackUsage[$fallback[$key][0]] === 1) {
                $chosen = collect([$fallback[$key][0] => null]);
            }
            if ($chosen->isEmpty()) continue;

            $qty = 0.0;
            foreach ($chosen as $pn => $limit) {
                $available = (float) ($remaining[$pn] ?? 0);
                $allocated = $matchedUsage->get($pn, 0) > 1
                    ? min($available, max(0, min($limit ?? $entry['row']->qty, $entry['row']->qty - $qty)))
                    : $available;
                $qty += $allocated;
                $remaining[$pn] = $available - $allocated;
            }
            $result[$key] = ['qty' => $qty, 'pn' => $chosen->keys()->implode(' / ')];
        }
        ksort($result);
        return $result;
    }

    private function workorderNumber(string $number): string
    {
        return 'W'.ltrim(strtoupper(trim($number)), 'W');
    }

    private static function partNumber(string $number): string
    {
        return mb_strtoupper(trim($number));
    }
}
