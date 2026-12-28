<?php

namespace App\Services;

use App\Models\EcRegisterEntry;
use App\Models\ProjectSetting;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class EcApprovalPresets
{
    public const SETTING = 'ec.approval_presets';

    public function defaults(): array
    {
        return ['revision' => 0, 'options' => EcRegisterEntry::DEFAULT_APPROVAL_CHOICES];
    }

    public function current(?array $presets = null): array
    {
        $presets ??= ProjectSetting::valueFor(self::SETTING, $this->defaults());
        // Only the picker changes. Never rewrite historical decisions, numbers or audit entries.
        $options = $this->normalize($presets['options']);
        $hasOem = collect($options)->contains(fn ($item) => strcasecmp($item['label'], 'Denied by OEM') === 0);
        $presets['options'] = [];
        foreach ($options as $option) {
            if ($option['action'] === 'rejected' && strcasecmp($option['label'], 'Denied') === 0) {
                if ($hasOem) continue;
                $option['label'] = 'Denied by OEM';
            }
            $presets['options'][] = $option;
        }

        return $presets;
    }

    public function normalize(array $options): array
    {
        return array_map(static function ($option) {
            if (is_string($option)) {
                $label = trim($option);
                return ['label' => $label, 'action' => EcRegisterEntry::legacyApprovalAction($label) ?? 'text'];
            }
            if (is_array($option) && is_string($option['label'] ?? null)) {
                $option['label'] = trim($option['label']);
            }
            return $option;
        }, $options);
    }

    public function selected(Request $request): ?array
    {
        if (!$request->filled('approval_choice')) return null;

        $data = $request->validate([
            'approval_choice' => 'required|string|max:100',
            'approval_choices_revision' => 'required|integer|min:0',
        ]);
        $presets = $this->current();
        $choice = collect($presets['options'])->firstWhere('label', $data['approval_choice']);
        if (!$choice || $presets['revision'] !== (int) $data['approval_choices_revision']) {
            throw ValidationException::withMessages(['approval_choice' => 'The approval choices changed. Reload the worksheet to choose again.']);
        }

        return $choice;
    }
}
