<?php

namespace App\Mail;

use App\Models\MarketingWoEstimateNotification;
use App\Models\MarketingWoEstimateOpenReminder;
use App\Models\ProjectSetting;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class MarketingWoEstimateDateMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public const VARIABLES = [
        'customer_name', 'workorder_no', 'wo_estimate_date', 'wo_estimate_amount', 'status',
        'ro_no', 'part_number', 'description', 'serial_number', 'task', 'terms',
        'invoice_amount', 'invoice_date', 'ship_date', 'awb_no', 'repeat_every_days', 'workorder_url', 'customer_url',
    ];
    public const OPEN_REMINDER_VARIABLES = [...self::VARIABLES, 'open_date', 'estimate_sent_date', 'days'];

    public function __construct(
        public MarketingWoEstimateNotification|MarketingWoEstimateOpenReminder $notification,
        private ?array $templates = null,
        private bool $preview = false,
        private ?int $repeatDays = null,
    ) {}

    public function build(): self
    {
        $workorder = $this->notification->workorder;
        $openReminder = $this->notification instanceof MarketingWoEstimateOpenReminder;
        $customer = $openReminder ? $workorder?->customer : ($this->notification->customer ?? $workorder?->customer);
        $templates = $this->templates ?? ($openReminder
            ? ProjectSetting::marketingWoEstimateOpenReminderSettings() : ProjectSetting::marketingWoEstimateEmailTemplates());
        $days = $this->repeatDays ?? ($openReminder
            ? ($templates['days'] ?? 10) : ProjectSetting::marketingWoEstimateEmailDelivery()['repeat_every_days']);
        $status = $workorder?->isDone() ? 'Complete' : ($workorder?->approve_at ? 'In Process'
            : ($openReminder ? 'Estimate pending' : 'Waiting Approval'));
        $values = [
            '{workorder_no}' => $workorder?->number ? 'W'.$workorder->number : 'Workorder',
            '{customer_name}' => trim((string) ($customer?->name ?? 'Customer')),
            '{wo_estimate_date}' => format_project_date($openReminder ? $workorder?->wo_estimate_date : $this->notification->estimate_date) ?? '-',
            '{wo_estimate_amount}' => $this->formatAmount($workorder?->wo_estimate_amount),
            '{status}' => $status,
            '{ro_no}' => $workorder?->customer_po ?? '-',
            '{part_number}' => $workorder?->unit?->part_number ?? '-',
            '{description}' => $workorder?->displayDescription() ?? '-',
            '{serial_number}' => $workorder?->serial_number ?? '-',
            '{task}' => $workorder?->instruction?->name ?? '-',
            '{terms}' => $workorder?->wo_terms ?? '-',
            '{invoice_amount}' => $this->formatAmount($workorder?->sales_invoice_amount),
            '{invoice_date}' => format_project_date($workorder?->sales_invoice_date) ?? '-',
            '{ship_date}' => format_project_date($workorder?->shipping_shipment_at) ?? '-',
            '{awb_no}' => $workorder?->shipping_awb_no ?? '-',
            '{repeat_every_days}' => (string) $days,
            '{days}' => (string) $days,
            '{open_date}' => format_project_date($workorder?->open_at ?? $workorder?->created_at) ?? '-',
            '{estimate_sent_date}' => format_project_date($workorder?->wo_estimate_sent_at) ?? '-',
        ];
        $links = [
            '{workorder_url}' => $workorder ? ($this->preview ? '#workorder' : route('mains.show', $workorder->id)) : '',
            '{customer_url}' => $customer ? ($this->preview ? '#customer' : route('marketing.index', ['customer' => $customer->id])) : '',
        ];
        $subject = str_replace(
            ["\r", "\n"],
            ' ',
            strtr($templates['subject_template'] ?? ProjectSetting::WO_ESTIMATE_EMAIL_SUBJECT, $values + $links)
        );
        $body = ProjectSetting::expandMarketingWoEstimateEmailBody($templates['body_template'] ?? null);

        return $this
            ->subject($subject)
            ->view('emails.marketing.wo_estimate_date')
            ->with(['bodyBlocks' => $this->bodyBlocks($body, $values + $links, $links)]);
    }

    private function formatAmount(int|float|string|null $amount): string
    {
        return $amount === null ? '-' : '$'.number_format((float) $amount, 2, '.', ',');
    }

    private function bodyBlocks(string $body, array $values, array $links): array
    {
        $blocks = [];
        $previousType = null;
        $format = fn (string $text): string => $this->formatInline(trim($text), $values, $links);

        foreach (preg_split('/\r\n|\n|\r/', $body) as $line) {
            $line = trim($line);
            if ($line === '') {
                $previousType = null;
                continue;
            }

            $cells = str_starts_with($line, '|') ? explode('|', $line, 3) : [];
            $type = count($cells) === 3 ? 'table' : 'text';
            if ($type !== $previousType) {
                $blocks[] = ['type' => $type, 'lines' => []];
                $previousType = $type;
            }

            $blocks[array_key_last($blocks)]['lines'][] = $type === 'table'
                ? [$format($cells[1]), $format($cells[2])]
                : $format($line);
        }

        return $blocks;
    }

    private function formatInline(string $text, array $values, array $links): string
    {
        $pattern = '\[[^\]]+\]\(\{(?:workorder_url|customer_url)\}\)';
        $segments = preg_split('/('.$pattern.')/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $html = '';

        foreach ($segments as $segment) {
            if (! preg_match('/^\[([^\]]+)\]\((\{(?:workorder_url|customer_url)\})\)$/D', $segment, $link)) {
                $html .= e(strtr($segment, $values));
                continue;
            }

            $label = e(strtr($link[1], $values));
            $url = $links[$link[2]];
            $html .= $url === '' ? $label : '<a href="'.e($url).'">'.$label.'</a>';
        }

        return $html;
    }
}
