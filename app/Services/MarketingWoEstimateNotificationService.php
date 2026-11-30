<?php

namespace App\Services;

use App\Mail\MarketingWoEstimateDateMail;
use App\Models\MarketingWoEstimateNotification;
use App\Models\ProjectSetting;
use App\Models\Workorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class MarketingWoEstimateNotificationService
{
    public function handleEstimateDateChange(
        Workorder $workorder,
        ?string $oldDate,
        ?string $newDate,
    ): ?MarketingWoEstimateNotification {
        if ($oldDate === $newDate) {
            return null;
        }

        $pending = MarketingWoEstimateNotification::query()
            ->where('workorder_id', $workorder->id)
            ->whereNull('sent_at');

        if ($newDate === null) {
            $pending->delete();

            return null;
        }

        $details = [
            'customer_id' => $workorder->customer_id,
            'estimate_date' => $newDate,
        ];

        if ($oldDate !== null) {
            $pending->update($details);

            return null;
        }

        if (! $this->isWaitingApproval($workorder) || ProjectSetting::marketingWoEstimateEmailRecipients() === []) {
            return null;
        }

        $delivery = ProjectSetting::marketingWoEstimateEmailDelivery();
        $now = now();
        $dueAt = $delivery['send_immediately'] ? $now : CarbonImmutable::parse($newDate, config('app.timezone'))
            ->startOfDay()
            ->addDays($delivery['repeat_every_days']);
        $notification = $pending->latest('id')->first() ?? new MarketingWoEstimateNotification(['workorder_id' => $workorder->id]);
        $notification->fill([...$details, 'triggered_at' => $now, 'due_at' => $dueAt, 'mail_error' => null])->save();

        return $delivery['send_immediately'] ? $notification : null;
    }

    public function rescheduleRepeats(int $repeatDays): void
    {
        $planned = MarketingWoEstimateNotification::query()
            ->whereNull('triggered_at')
            ->whereNull('sent_at')
            ->whereNull('mail_error');

        if ($repeatDays === 0) {
            $planned->delete();
            return;
        }

        $planned->select('id', 'created_at')->chunkById(200, function ($reminders) use ($planned, $repeatDays): void {
            foreach ($reminders as $reminder) {
                (clone $planned)->whereKey($reminder->id)->update([
                    'due_at' => $reminder->created_at->copy()->startOfDay()->addDays($repeatDays),
                ]);
            }
        });
    }

    public function sendDue(bool $dryRun = false): int
    {
        $recipients = ProjectSetting::marketingWoEstimateEmailRecipients();
        if ($recipients === []) {
            return 0;
        }

        $ids = MarketingWoEstimateNotification::query()
            ->whereNull('sent_at')
            ->where('due_at', '<=', now())
            ->orderBy('due_at')
            ->orderBy('id')
            ->pluck('id');

        $sent = 0;
        foreach ($ids as $id) {
            if ($this->sendNotification($id, $recipients, $dryRun)) {
                $sent++;
            }
        }

        return $sent;
    }

    public function sendNotification(int $id, ?array $recipients = null, bool $dryRun = false): bool
    {
        $recipients ??= ProjectSetting::marketingWoEstimateEmailRecipients();
        if ($recipients === []) {
            return false;
        }

        $workorderId = MarketingWoEstimateNotification::query()->whereKey($id)->value('workorder_id');
        if (! $workorderId) {
            return false;
        }

        return DB::transaction(function () use ($id, $workorderId, $recipients, $dryRun): bool {
            // Lock in the same order as the estimate date update.
            $workorder = Workorder::query()->whereKey($workorderId)->lockForUpdate()->first();
            $notification = MarketingWoEstimateNotification::query()
                ->whereNull('sent_at')
                ->where('due_at', '<=', now())
                ->with('customer')
                ->lockForUpdate()
                ->find($id);
            if (! $notification) {
                return false;
            }

            $delivery = ProjectSetting::marketingWoEstimateEmailDelivery();
            $repeatDays = $delivery['repeat_every_days'];
            if (! $workorder?->wo_estimate_date
                || ! $this->isWaitingApproval($workorder)
                || (! $notification->triggered_at && ! $delivery['repeat_enabled'])) {
                if (! $dryRun) {
                    $notification->delete();
                }

                return false;
            }

            if ($dryRun) {
                return true;
            }

            $notification->setRelation('workorder', $workorder->loadMissing('unit', 'instruction'));
            $delivered = $notification->recipients ?? [];
            $mailError = null;
            try {
                foreach (array_diff($recipients, $delivered) as $email) {
                    Mail::to($email)->send(new MarketingWoEstimateDateMail($notification, repeatDays: $repeatDays));
                    $delivered[] = $email;
                }
            } catch (\Throwable $e) {
                $mailError = $e->getMessage();
            }

            $sentAt = $mailError === null ? now() : null;
            $notification->fill([
                'sent_at' => $sentAt,
                'recipients' => $delivered,
                'mail_error' => $mailError,
            ])->save();

            if ($sentAt && $delivery['repeat_enabled']) {
                MarketingWoEstimateNotification::query()->firstOrCreate([
                    'workorder_id' => $workorderId,
                    'sent_at' => null,
                ], [
                    'customer_id' => $workorder->customer_id,
                    'estimate_date' => $workorder->wo_estimate_date,
                    // Only the initial reminder is triggered by entering the date.
                    'triggered_at' => null,
                    'due_at' => $sentAt->copy()->startOfDay()->addDays($repeatDays),
                ]);
            }

            return $sentAt !== null;
        });
    }

    private function isWaitingApproval(Workorder $workorder): bool
    {
        return $workorder->approve_at === null && ! $workorder->isDone();
    }
}
