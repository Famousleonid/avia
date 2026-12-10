<?php

namespace App\Services;

use App\Models\MarketingWoFile;
use App\Models\User;
use App\Models\Workorder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SalesNotificationFeed
{
    public const CATEGORIES = [
        'estimates' => ['label' => 'Estimate updates', 'icon' => 'file-earmark-text', 'description' => 'Estimates ready to send to a customer.'],
        'invoices' => ['label' => 'Invoice updates', 'icon' => 'receipt', 'description' => 'Invoices ready to send to a customer.'],
        'follow-up' => ['label' => 'Needs follow-up', 'icon' => 'clock-history', 'description' => 'Workorders that need a next step.'],
        'urgent' => ['label' => 'Urgent', 'icon' => 'exclamation-circle', 'description' => 'Messages that need immediate attention.'],
    ];

    public function publishFile(Workorder $workorder, MarketingWoFile $file): void
    {
        $category = match ($file->category) {
            'estimate' => 'estimates',
            'invoice' => 'invoices',
            default => null,
        };
        if ($category === null) {
            return;
        }

        $label = $file->categoryLabel();
        $this->publishOnce([
            'category' => $category,
            'source_key' => 'marketing-file:'.$file->id,
            'workorder_id' => $workorder->id,
            'created_by_user_id' => $file->uploaded_by_user_id,
            'title' => $label.' ready to send',
            'context' => $this->workorderContext($workorder),
            'message' => $file->display_name.($file->comment ? "\n".$file->comment : ''),
            'created_at' => now(),
        ]);
    }

    public function publishEstimateReminder(Workorder $workorder, int $days): void
    {
        $this->publishOnce([
            'category' => 'follow-up',
            'source_key' => 'estimate-overdue:'.$workorder->id,
            'workorder_id' => $workorder->id,
            'title' => "Estimate pending after {$days} days",
            'context' => $this->workorderContext($workorder),
            'message' => "This workorder has been open for at least {$days} calendar days. Check whether the estimate has been prepared and sent to Sales.",
            'created_at' => now(),
        ]);
    }

    public function publishUrgent(User $actor, string $title, string $message, ?Workorder $workorder = null): void
    {
        DB::table('sales_notifications')->insert([
            'category' => 'urgent',
            'workorder_id' => $workorder?->id,
            'created_by_user_id' => $actor->id,
            'title' => $title,
            'context' => Str::limit(($workorder ? $this->workorderContext($workorder).' · ' : '').$actor->name, 255, ''),
            'message' => $message,
            'created_at' => now(),
        ]);
    }

    public function lists(int $userId, ?string $category = null): array
    {
        $categories = $category === null ? array_keys(self::CATEGORIES) : [$category];
        $rows = $this->visibleTo($userId)
            ->leftJoin('workorders as wo', fn ($join) => $join->on('wo.id', '=', 'n.workorder_id')
                ->whereNull('wo.deleted_at')->where('wo.is_draft', false))
            ->whereIn('n.category', $categories)
            ->orderByDesc('n.id')
            ->get(['n.category', 'n.id', 'n.title', 'n.context', 'n.message', 'n.created_at', 's.read_at', 'wo.number'])
            ->groupBy('category');

        return collect($categories)->mapWithKeys(fn (string $key) => [
            $key => $this->formatList($rows->get($key, collect()), $key),
        ])->all();
    }

    private function formatList(Collection $items, string $category): array
    {
        return [
            'count' => $items->count(),
            'through_id' => $items->first()?->id,
            'items' => $items->map(function ($row) use ($category) {
                $params = ['tab' => 'all_workorders', 'wo' => $row->number];
                if (in_array($category, ['estimates', 'invoices'], true)) {
                    $params += ['files' => 1, 'file_category' => $category === 'estimates' ? 'estimate' : 'invoice'];
                }
                $time = Carbon::parse($row->created_at);

                return [
                    'id' => $row->id,
                    'title' => $row->title,
                    'context' => $row->context,
                    'message' => $row->message,
                    'time' => $time->format('d/M/Y H:i'),
                    'iso_time' => $time->toIso8601String(),
                    'viewed' => $row->read_at !== null,
                    'url' => $row->number ? route('marketing.index', $params) : null,
                ];
            })->values(),
        ];
    }

    public function markRead(int $userId, int $id): void
    {
        $this->writeState($userId, [$id], 'read_at');
    }

    public function clear(int $userId, int $id): void
    {
        $this->writeState($userId, [$id], 'cleared_at');
    }

    public function clearCategory(int $userId, string $category, int $throughId): void
    {
        $this->visibleTo($userId)
            ->where('n.category', $category)->where('n.id', '<=', $throughId)
            ->select('n.id')->chunkById(250, function ($rows) use ($userId): void {
                $this->writeState($userId, $rows->pluck('id')->all(), 'cleared_at');
            }, 'n.id', 'id');
    }

    private function visibleTo(int $userId): Builder
    {
        return DB::table('sales_notifications as n')
            ->leftJoin('sales_notification_states as s', fn ($join) => $join
                ->on('s.sales_notification_id', '=', 'n.id')->where('s.user_id', $userId))
            ->whereNull('s.cleared_at');
    }

    private function writeState(int $userId, array $ids, string $column): void
    {
        $time = now();
        $rows = array_map(fn ($id) => ['sales_notification_id' => $id, 'user_id' => $userId, $column => $time], $ids);
        DB::table('sales_notification_states')->upsert($rows, ['sales_notification_id', 'user_id'], [$column]);
    }

    private function publishOnce(array $notice): void
    {
        DB::table('sales_notifications')->upsert([$notice], ['source_key'], ['source_key']);
    }

    private function workorderContext(Workorder $workorder): string
    {
        return Str::limit('W'.$workorder->number.($workorder->customer ? ' · '.$workorder->customer->name : ''), 255, '');
    }
}
