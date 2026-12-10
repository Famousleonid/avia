<?php

namespace App\Services;

use App\Mail\MarketingWoEstimateDateMail;
use App\Models\ProjectSetting;
use App\Models\Workorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class MarketingWoEstimateOpenReminderService
{
    public function publishDue(SalesNotificationFeed $feed): void
    {
        $days = ProjectSetting::marketingWoEstimateOpenReminderSettings()['days'];
        $cutoff = today()->subDays($days)->toDateString();
        $this->eligibleOrders($cutoff)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('sales_notifications')
                ->whereColumn('sales_notifications.workorder_id', 'workorders.id')
                ->where('sales_notifications.category', 'follow-up')
                ->where('sales_notifications.source_key', 'like', 'estimate-overdue:%'))
            ->select('workorders.id')->chunkById(100, function ($candidates) use ($cutoff, $days, $feed): void {
                foreach ($candidates as $candidate) {
                    DB::transaction(function () use ($candidate, $cutoff, $days, $feed): void {
                        $order = $this->eligibleOrders($cutoff)->whereKey($candidate->id)->lockForUpdate()->first();
                        if ($order) {
                            $feed->publishEstimateReminder($order, $days);
                        }
                    });
                }
            });
    }

    public function sendDue(bool $dryRun = false): int
    {
        $settings = ProjectSetting::marketingWoEstimateOpenReminderSettings();
        if ($settings['emails'] === []) {
            return 0;
        }

        $cutoff = today()->subDays($settings['days'])->toDateString();
        $eligible = $this->eligibleOrders($cutoff)
            ->whereDoesntHave('estimateOpenReminder', fn (Builder $query) => $query->whereNotNull('sent_at'));

        if ($dryRun) {
            return $eligible->count();
        }

        $sent = 0;
        $eligible->select('id')->chunkById(100, function ($orders) use ($cutoff, $settings, &$sent): void {
            foreach ($orders as $candidate) {
                if ($this->send($candidate->id, $cutoff, $settings)) {
                    $sent++;
                }
            }
        });

        return $sent;
    }

    private function eligibleOrders(string $cutoff): Builder
    {
        return Workorder::query()->notCompleted()->whereNull('approve_at')
            ->whereRaw('DATE(COALESCE(open_at, created_at)) <= ?', [$cutoff])
            ->where(fn (Builder $query) => $query->whereNull('wo_estimate_date')
                ->orWhereNull('wo_estimate_amount')->orWhereNull('wo_estimate_sent_at'));
    }

    private function send(int $id, string $cutoff, array $settings): bool
    {
        return DB::transaction(function () use ($id, $cutoff, $settings): bool {
            // The Sales editor locks the same workorder before saving commercial fields.
            $order = $this->eligibleOrders($cutoff)->whereKey($id)->lockForUpdate()->first();
            if (! $order) {
                return false;
            }

            $reminder = $order->estimateOpenReminder()->firstOrNew();
            if ($reminder->sent_at !== null) {
                return false;
            }

            $reminder->setRelation('workorder', $order->load(['customer', 'unit', 'instruction']));
            $delivered = $reminder->recipients ?? [];
            $error = null;
            foreach (array_diff($settings['emails'], $delivered) as $email) {
                try {
                    Mail::to($email)->send(new MarketingWoEstimateDateMail($reminder, $settings));
                    $delivered[] = $email;
                } catch (\Throwable $exception) {
                    $error = $exception->getMessage();
                }
            }

            $reminder->fill([
                'recipients' => $delivered,
                'mail_error' => $error,
                'sent_at' => $error === null ? now() : null,
            ])->save();

            return $error === null;
        });
    }
}
