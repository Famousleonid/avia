<?php

namespace App\Services;

use App\Models\NotificationEventEmail;
use App\Models\NotificationEventRule;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\HtmlString;
use RuntimeException;
use Throwable;

class NotificationEventEmailDelivery
{
    public function __construct(private NotificationEventRuleResolver $resolver)
    {
    }

    public function enqueue(
        NotificationEventRule $rule,
        Model $subject,
        array $message,
        ?int $repeatMinutes = null,
        ?CarbonInterface $occurrenceStart = null,
    ): void {
        $addresses = $this->resolver->emailAddresses($rule, $message);
        if ($addresses->isEmpty()) {
            return;
        }

        $mail = $this->resolver->renderEmail($rule, $message);
        $now = now();
        $rows = $addresses->map(fn (string $address) => [
            'notification_event_rule_id' => $rule->id,
            'event_key' => $rule->event_key,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'recipient_address' => $address,
            'repeat_key' => $repeatMinutes === null && $occurrenceStart === null ? null : hash('sha256', implode('|', [
                $rule->id, $rule->event_key, $subject->getMorphClass(), $subject->getKey(), strtolower($address),
            ])),
            'message_subject' => $mail['subject'],
            'message_body' => $mail['body'],
            'message_html' => $mail['html'],
            'available_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        if ($occurrenceStart) {
            $this->enqueueAnnual($rows, $occurrenceStart);
            return;
        }

        if ($repeatMinutes === null) {
            NotificationEventEmail::query()->insert($rows);
            return;
        }

        NotificationEventEmail::query()->insertOrIgnore($rows);
        if ($repeatMinutes > 0) {
            NotificationEventEmail::query()
                ->whereIn('repeat_key', array_column($rows, 'repeat_key'))
                ->where('sent_at', '<=', $now->copy()->subMinutes($repeatMinutes))
                ->update([
                    'message_subject' => $mail['subject'],
                    'message_body' => $mail['body'],
                    'message_html' => $mail['html'],
                    'sent_at' => null,
                    'attempts' => 0,
                    'available_at' => $now,
                ]);
        }
    }

    private function enqueueAnnual(array $rows, CarbonInterface $occurrenceStart): void
    {
        DB::transaction(function () use ($rows, $occurrenceStart): void {
            // Respect deliveries from before the repeat key included an occurrence.
            $legacyKeysThisYear = NotificationEventEmail::query()
                ->whereIn('repeat_key', array_column($rows, 'repeat_key'))
                ->where(fn ($query) => $query
                    ->where('created_at', '>=', $occurrenceStart)
                    ->orWhere(fn ($legacy) => $legacy
                        ->where('available_at', '>=', $occurrenceStart)
                        ->where('sent_at', '>=', $occurrenceStart)))
                ->pluck('repeat_key')
                ->flip();

            $first = $rows[0];
            NotificationEventEmail::query()
                ->where('notification_event_rule_id', $first['notification_event_rule_id'])
                ->where('event_key', $first['event_key'])
                ->where('subject_type', $first['subject_type'])
                ->where('subject_id', $first['subject_id'])
                ->whereIn('recipient_address', array_column($rows, 'recipient_address'))
                ->whereNull('sent_at')
                ->where('created_at', '<', $occurrenceStart)
                ->delete();

            $annualRows = [];
            foreach ($rows as $row) {
                if (! $legacyKeysThisYear->has($row['repeat_key'])) {
                    $row['repeat_key'] = hash('sha256', $row['repeat_key'].'|'.$occurrenceStart->toDateString());
                    $annualRows[] = $row;
                }
            }

            if ($annualRows !== []) {
                NotificationEventEmail::query()->insertOrIgnore($annualRows);
            }
        }, 3);
    }

    public function sendDue(): int
    {
        $ids = NotificationEventEmail::query()
            ->whereNull('sent_at')
            ->where('available_at', '<=', now())
            ->orderBy('available_at')
            ->orderBy('id')
            ->limit(100)
            ->pluck('id');

        $sent = 0;
        foreach ($ids as $id) {
            if ($this->sendOne((int) $id)) {
                $sent++;
            }
        }

        return $sent;
    }

    private function sendOne(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $email = NotificationEventEmail::query()
                ->whereNull('sent_at')
                ->where('available_at', '<=', now())
                ->lockForUpdate()
                ->find($id);
            if (! $email) {
                return false;
            }

            $stillSelected = $email->rule()
                ->where('enabled', true)
                ->where('event_key', $email->event_key)
                ->whereHas('recipients', fn ($query) => $query
                    ->where('recipient_type', 'email')
                    ->where('recipient_value', $email->recipient_address))
                ->exists();
            if (! $stillSelected) {
                $email->delete();
                return false;
            }

            try {
                $address = fn (Message $message) => $message
                    ->to($email->recipient_address)
                    ->subject($email->message_subject);
                $sent = $email->message_html === null
                    ? Mail::raw($email->message_body, $address)
                    : Mail::send(['html' => new HtmlString($email->message_html), 'raw' => $email->message_body], [], $address);
                if ($sent === null) {
                    throw new RuntimeException('Mail delivery was cancelled.');
                }
            } catch (Throwable $exception) {
                $attempts = (int) $email->attempts + 1;
                $email->forceFill([
                    'attempts' => $attempts,
                    'available_at' => now()->addMinutes(5 * min($attempts, 12)),
                ])->save();
                Log::warning('Notification event email delivery deferred.', [
                    'notification_event_email_id' => $email->id,
                    'attempts' => $attempts,
                    'exception' => get_class($exception),
                ]);

                return false;
            }

            $email->forceFill(['sent_at' => now()])->save();

            return true;
        });
    }
}
