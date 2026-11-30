<?php
// app/Services/Events/EventRunner.php
namespace App\Services\Events;

use App\Models\EventLog;
use App\Models\NotificationEventRule;
use App\Models\User;
use App\Notifications\NewMessageNotification;
use App\Services\NotificationEventEmailDelivery;
use App\Services\NotificationEventRegistry;
use App\Services\NotificationEventRuleResolver;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class EventRunner
{
    public function __construct(
        protected NotificationEventRuleResolver $ruleResolver,
        protected NotificationEventRegistry $registry,
        protected NotificationEventEmailDelivery $emailDelivery,
    ) {}

    /** @param EventDefinition[] $events */
    public function run(array $events): void
    {
        foreach ($events as $event) {
            $occurrenceStart = $event instanceof AnnualEventDefinition ? $event->occurrenceStartsAt() : null;
            $subjects = $event->dueSubjects();

            foreach ($subjects as $subject) {

                if (method_exists($event, 'shouldRun') && !$event->shouldRun($subject)) {
                    continue;
                }

                $msg = $event->message($subject);

                if (!$msg || !is_array($msg)) {
                    continue;
                }

                $rules = $this->ruleResolver->activeRules($event->key());

                if ($rules->isNotEmpty()) {
                    foreach ($rules as $rule) {
                        $ruleMsg = $this->ruleResolver->renderMessage($rule, $msg);
                        $recipients = $this->ruleResolver->recipients($rule, $subject, $ruleMsg);
                        $repeatMin = $occurrenceStart ? 0 : $rule->repeatEveryMinutes($event->repeatEveryMinutes());
                        $this->emailDelivery->enqueue($rule, $subject, $ruleMsg, $repeatMin, $occurrenceStart);

                        foreach ($recipients as $recipient) {
                            $this->sendToRecipient($event, $subject, $recipient, $ruleMsg, $repeatMin, $rule, $occurrenceStart);
                        }
                    }

                    continue;
                }

                if ($this->registry->get($event->key()) !== null) {
                    continue;
                }

                $recipients = $event->recipients($subject) ?? [];

                foreach ($recipients as $recipient) {
                    $repeatMin = method_exists($event, 'oncePerDay') && $event->oncePerDay()
                        ? 60 * 24
                        : (int)($event->repeatEveryMinutes() ?? 0);

                    $this->sendToRecipient($event, $subject, $recipient, $msg, $repeatMin, occurrenceStart: $occurrenceStart);
                }
            }
        }
    }

    protected function sendToRecipient(
        EventDefinition $event,
        mixed $subject,
        mixed $recipient,
        array $msg,
        int $repeatMin,
        ?NotificationEventRule $rule = null,
        ?CarbonInterface $occurrenceStart = null,
    ): void {
        if (!$recipient instanceof User) {
            return;
        }

        if (($rule?->respect_user_preferences ?? true) && ! $this->ruleResolver->canReceiveEventNotification($recipient, $msg)) {
            return;
        }

        if ($occurrenceStart) {
            DB::transaction(function () use ($event, $subject, $recipient, $msg, $repeatMin, $rule, $occurrenceStart): void {
                // Serialize concurrent runs even before the first delivery log exists.
                if ($subject->newQuery()->whereKey($subject->getKey())->lockForUpdate()->first([$subject->getKeyName()])) {
                    $this->sendIfDue($event, $subject, $recipient, $msg, $repeatMin, $rule, $occurrenceStart);
                }
            });

            return;
        }

        $this->sendIfDue($event, $subject, $recipient, $msg, $repeatMin, $rule, null);
    }

    private function sendIfDue(
        EventDefinition $event,
        mixed $subject,
        User $recipient,
        array $msg,
        int $repeatMin,
        ?NotificationEventRule $rule,
        ?CarbonInterface $occurrenceStart,
    ): void {
        $query = EventLog::query();
        if ($occurrenceStart) {
            $query->orderByDesc('last_sent_at')->lockForUpdate();
        }
        $log = $query->firstOrNew([
            'event_key' => $event->key(),
            'notification_event_rule_id' => $rule?->id,
            'subject_type' => get_class($subject),
            'subject_id' => $subject->getKey(),
            'recipient_user_id' => $recipient->id,
        ]);

        if ($log->last_sent_at) {
            $alreadySent = $occurrenceStart
                ? $log->last_sent_at->greaterThanOrEqualTo($occurrenceStart)
                : $repeatMin === 0 || $log->last_sent_at->copy()->addMinutes($repeatMin)->isFuture();
            if ($alreadySent) {
                return;
            }
        }

        $recipient->notify(new NewMessageNotification(
            fromUserId: (int)($msg['fromUserId'] ?? $msg['from_user_id'] ?? 0),
            fromName: (string)($msg['fromName'] ?? $msg['from_name'] ?? 'System'),
            text: (string)($msg['text'] ?? ''),
            url: $msg['url'] ?? null,

            type: $msg['type'] ?? null,
            event: $msg['event'] ?? null,
            ui: $msg['ui'] ?? [],
            severity: $msg['severity'] ?? null,
            title: $msg['title'] ?? null,
            payload: $msg['payload'] ?? [],
        ));

        $now = now();
        if (!$log->first_sent_at) {
            $log->first_sent_at = $now;
        }
        $log->last_sent_at = $now;
        $log->sent_count = (int)($log->sent_count ?? 0) + 1;
        $log->save();
    }

}
