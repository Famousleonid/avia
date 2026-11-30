<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProjectSetting extends Model
{
    public const PRINT_FORMS_QR_ENABLED = 'print_forms.qr_enabled';
    public const MARKETING_WO_ESTIMATE_EMAIL = 'marketing.wo_estimate_email';
    public const WO_ESTIMATE_EMAIL_SUBJECT = 'WO Waiting Approval reminder after {repeat_every_days} days: {workorder_no} / {customer_name}';
    public const WO_ESTIMATE_EMAIL_DETAILS = <<<'TEMPLATE'
| Customer | {customer_name}
| WO # | {workorder_no}
| WO Estimate Date | {wo_estimate_date}
| WO Estimate | {wo_estimate_amount}
| Status | {status}
| RO # | {ro_no}
| Part Number | {part_number}
| Description | {description}
| Serial Number | {serial_number}
| Task | {task}
| Terms | {terms}
| Invoice | {invoice_amount}
| Invoice Date | {invoice_date}
| Ship Date | {ship_date}
| AWB # | {awb_no}

[Open workorder]({workorder_url}) | [Open marketing customer]({customer_url})
TEMPLATE;
    public const WO_ESTIMATE_EMAIL_BODY = "This WO is still Waiting Approval after its WO Estimate Date.\n\n".self::WO_ESTIMATE_EMAIL_DETAILS;

    protected $fillable = [
        'key',
        'value',
    ];

    protected $casts = [
        'value' => 'array',
    ];

    public static function boolean(string $key, bool $default = false): bool
    {
        try {
            $setting = self::query()->where('key', $key)->first();
        } catch (\Throwable) {
            return $default;
        }

        if (! $setting) {
            return $default;
        }

        return (bool) data_get($setting->value, 'enabled', $default);
    }

    public static function setBoolean(string $key, bool $enabled): self
    {
        return self::query()->updateOrCreate(
            ['key' => $key],
            ['value' => ['enabled' => $enabled]]
        );
    }

    public static function valueFor(string $key, array $default = []): array
    {
        try {
            $setting = self::query()->where('key', $key)->first();
        } catch (\Throwable) {
            return $default;
        }

        return is_array($setting?->value) ? $setting->value : $default;
    }

    /**
     * @return list<string>
     */
    public static function marketingWoEstimateEmailRecipients(): array
    {
        $value = self::valueFor(self::MARKETING_WO_ESTIMATE_EMAIL);
        $emails = data_get($value, 'emails', []);

        if (! is_array($emails)) {
            return [];
        }

        return collect($emails)
            ->map(fn ($email): string => trim((string) $email))
            ->filter(fn (string $email): bool => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values()
            ->all();
    }

    public static function marketingWoEstimateEmailTemplates(): array
    {
        $value = self::valueFor(self::MARKETING_WO_ESTIMATE_EMAIL);
        $subject = $value['subject_template'] ?? self::WO_ESTIMATE_EMAIL_SUBJECT;
        $body = $value['body_template'] ?? self::WO_ESTIMATE_EMAIL_BODY;

        if (! array_key_exists('send_immediately', $value)
            && $subject === 'WO Estimate Date entered: {workorder_no} / {customer_name}'
            && $body === "WO Estimate Date was entered for {workorder_no}.\n\n{workorder_details}") {
            $subject = self::WO_ESTIMATE_EMAIL_SUBJECT;
            $body = self::WO_ESTIMATE_EMAIL_BODY;
        }

        if (! array_key_exists('repeat_enabled', $value)
            && $subject === 'WO Waiting Approval reminder: {workorder_no} / {customer_name}') {
            $subject = self::WO_ESTIMATE_EMAIL_SUBJECT;
        }

        return [
            'subject_template' => $subject,
            'body_template' => self::expandMarketingWoEstimateEmailBody($body),
        ];
    }

    public static function expandMarketingWoEstimateEmailBody(?string $body): string
    {
        return trim(preg_replace(
            '/[ \t\r\n]*\{workorder_details\}[ \t\r\n]*/',
            "\n\n".self::WO_ESTIMATE_EMAIL_DETAILS."\n\n",
            $body ?? self::WO_ESTIMATE_EMAIL_BODY
        ));
    }

    public static function marketingWoEstimateEmailDelivery(): array
    {
        $value = self::valueFor(self::MARKETING_WO_ESTIMATE_EMAIL);
        $days = max(0, min(365, (int) ($value['repeat_every_days'] ?? $value['delay_days'] ?? 5)));

        return [
            'send_immediately' => (bool) ($value['send_immediately'] ?? false),
            'repeat_every_days' => $days,
            'repeat_enabled' => $days > 0 && (bool) ($value['repeat_enabled'] ?? array_key_exists('repeat_every_days', $value)),
        ];
    }

    /**
     * @param  list<string>  $emails
     */
    public static function setMarketingWoEstimateEmailSettings(
        array $emails,
        ?string $subjectTemplate = null,
        ?string $bodyTemplate = null,
        bool $sendImmediately = false,
        int $repeatEveryDays = 5,
        bool $repeatEnabled = false,
    ): self {
        return self::query()->updateOrCreate(
            ['key' => self::MARKETING_WO_ESTIMATE_EMAIL],
            ['value' => [
                'emails' => array_values($emails),
                'subject_template' => $subjectTemplate ?? self::WO_ESTIMATE_EMAIL_SUBJECT,
                'body_template' => self::expandMarketingWoEstimateEmailBody($bodyTemplate),
                'send_immediately' => $sendImmediately,
                'repeat_every_days' => $repeatEveryDays,
                'repeat_enabled' => $repeatEnabled && $repeatEveryDays > 0,
            ]]
        );
    }
}
