<?php

namespace App\Services;

use App\Models\Country;
use App\Models\Tdr;
use App\Models\Workorder;

class WorkEstimate
{
    public const MAX_LINES = 2500;

    public const PAPER_HEADER_FIELDS = [
        'fax' => 'Fax #', 'code' => 'Code', 'site' => 'Site', 'station' => 'Station',
        'make' => 'Make', 'model' => 'Model', 'mfg' => 'Mfg',
        'tsn' => 'TSN', 'tso' => 'TSO', 'tsr' => 'TSR', 'csn' => 'CSN', 'cso' => 'CSO', 'csr' => 'CSR',
        'engine_number' => 'Engine Number', 'tail_number' => 'Tail Number',
    ];

    public function __construct(
        private WorkorderPartsList $parts,
        private TdrInspectionLinesBuilder $inspections,
    ) {
    }

    public function initialDraft(Workorder $workorder): array
    {
        $workorder->loadMissing([
            'unit', 'instruction', 'customer.marketingProfile.countryRef', 'customer.marketingContacts',
        ]);

        $repairs = $workorder->tdrs()->where('use_tdr', true)
            ->whereHas('necessaries', fn ($query) => $query->where('name', 'Repair'))
            ->with('component')->inDisplayOrder()->get()
            ->filter(fn (Tdr $tdr) => $tdr->component && !$tdr->isScrapped());

        $rows = $this->parts->rows($workorder)->reject(fn ($row) => $row->crossed_out || $row->qty <= 0)
            ->map(fn ($row) => $this->line($row->component->part_number, $row->component->name, (int) $row->qty, 'Consumable'))
            ->concat($repairs->map(fn (Tdr $tdr) => $this->line(
                $tdr->component->part_number, $tdr->component->name, (int) $tdr->qty, 'Repair',
            )))
            ->sort(fn (array $a, array $b) => strnatcasecmp($a['part_number'], $b['part_number']))->values();

        $customer = $workorder->customer;
        $profile = $customer?->marketingProfile;
        $shipping = collect($profile?->address_categories)->firstWhere('key', 'shipping');
        $contact = $customer?->marketingContacts->first(fn ($item) => $item->is_active
            && in_array($item->contact_type, ['WO Estimates', 'WO Estimates/ Invoices'], true));
        $customerAddress = collect([
            $customer?->name,
            $this->address($profile?->getAttributes() ?? [], $profile?->countryRef?->name),
        ])->filter()->implode("\n");
        $shippingAddress = $shipping ? $this->address($shipping) : '';
        $partNumber = trim((string) $workorder->unit?->part_number);
        $amendment = trim((string) $workorder->amdt);
        $targetPart = trim((string) $workorder->modified);
        $instruction = trim((string) $workorder->instruction?->name);

        return [
            'revision' => 0,
            'header' => [
                'to' => $customerAddress,
                'ship_to' => $shippingAddress !== '' ? $customer?->name . "\n" . $shippingAddress : '',
                'reference' => (string) $workorder->customer_po,
                'phone' => (string) $contact?->phone,
                'email' => (string) $contact?->email,
                'part_number' => $targetPart ?: trim($partNumber . ($amendment !== '' ? ' Amdt. ' . $amendment : '')),
                'description' => (string) $workorder->displayDescription(),
                'serial_number' => (string) $workorder->serial_number,
                'quantity' => 1,
                'date' => $workorder->wo_estimate_date?->format('Y-m-d'),
                'currency' => '',
            ] + array_fill_keys(array_keys(self::PAPER_HEADER_FIELDS), ''),
            'sections' => [
                'symptoms' => strcasecmp($instruction, 'Overhaul') === 0 && $partNumber !== '' && $targetPart !== ''
                    ? "To be Overhauled and Modified from P/N {$partNumber} to P/N {$targetPart}" : $instruction,
                'faults' => collect($this->inspections->build($workorder))->map(fn ($line) => strip_tags($line))->implode("\n"),
                'corrective_actions' => '',
                'tariff_surcharge' => '',
                'terms' => '',
            ],
            'lines' => $rows->all(),
        ];
    }

    public function repairLinesFirst(array $lines): array
    {
        [$repairs, $other] = collect($lines)->partition(
            fn (array $line): bool => strcasecmp(trim($line['category'] ?? ''), 'Repair') === 0,
        );

        return $repairs->concat($other)->values()->all();
    }

    public function draftForDisplay(array $draft): array
    {
        $draft['lines'] = $this->repairLinesFirst($draft['lines']);
        $draft['header'] += array_fill_keys(array_keys(self::PAPER_HEADER_FIELDS), '');
        $draft['sections'] += ['tariff_surcharge' => ''];
        if (is_string($draft['sections']['symptoms'])) {
            $draft['sections']['symptoms'] = preg_replace(
                '/\AOverhaul\RModification from P\/N ([^\r\n]+) to P\/N ([^\r\n]+)\.\z/i',
                'To be Overhauled and Modified from P/N $1 to P/N $2', $draft['sections']['symptoms'],
            );
        }
        $correctiveActions = $draft['sections']['corrective_actions'];
        if (is_string($correctiveActions) && str_starts_with($correctiveActions, 'Planned processes: ')) {
            // Earlier drafts started with this generated one-line list.
            $draft['sections']['corrective_actions'] = preg_replace(
                '/\APlanned processes: [^\r\n]*\.(?:\R|$)/', '', $correctiveActions,
            );
        }

        return $draft;
    }

    private function line(?string $partNumber, ?string $description, int $quantity, string $category): array
    {
        return [
            'part_number' => (string) $partNumber,
            'description' => (string) $description,
            'quantity' => max(0, $quantity),
            'condition' => '',
            'category' => $category,
            'unit_price' => null,
        ];
    }

    private function address(array $address, ?string $countryName = null): string
    {
        $country = $countryName ?: ($address['country'] ?? null);
        if (!$country && !empty($address['country_id'])) {
            $country = Country::whereKey($address['country_id'])->value('name');
        }

        return collect([
            $address['street_address'] ?? $address['address'] ?? null,
            collect([$address['city'] ?? null, $address['state_province'] ?? null, $address['post_code'] ?? null])->filter()->implode(' '),
            $country,
        ])->filter()->implode("\n");
    }
}
