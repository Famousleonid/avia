<?php

namespace App\Http\Controllers\General;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Workorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    private array $workorderMetaCache = [];

    public function index(Request $request)
    {
        app(\App\Services\ProcessReminderCloser::class)->forUser($request->user());
        $user = $request->user();

        $notifications = $user->notifications()
            ->latest()
            ->paginate(30)
            ->through(function ($n) use ($user) {
                $d = $this->notificationData($n->data);

                return (object)[
                    'id' => $n->id,
                    'read_at' => $n->read_at,
                    'type' => $d['type'] ?? null,
                    'event' => $d['event'] ?? null,
                    'severity' => $d['severity'] ?? 'info',
                    'ui' => $d['ui'] ?? [],
                    'payload' => $d['payload'] ?? [],
                    'from_name' => $d['from_name'] ?? $d['by_user_name'] ?? 'System',
                    'from_user_id' => $d['from_user_id'] ?? null,
                    'to_name' => $user->selection_name,
                    'text' => $d['text'] ?? '',
                    'url' => $d['url'] ?? null,
                    'created_at_human' => optional($n->created_at)->diffForHumans(),
                    'created_at' => $n->created_at,
                ];
            });

        return view('notifications.index', compact('notifications'));
    }

    public function unreadCount(Request $request)
    {
        app(\App\Services\ProcessReminderCloser::class)->forUser($request->user());
        $count = $request->user()->unreadNotifications()->count();
        return response()->json(['count' => $count]);
    }

    public function latest(Request $request)
    {
        app(\App\Services\ProcessReminderCloser::class)->forUser($request->user());
        $user = $request->user();

        $perPage = (int) $request->get('per_page', 10);
        $perPage = max(1, min($perPage, 50));

        $page = (int) $request->get('page', 1);
        $page = max(1, $page);

        $paginator = $user->unreadNotifications()
            ->latest()
            ->paginate($perPage, ['*'], 'page', $page);

        $items = $paginator->getCollection()->map(function ($n) use ($user) {
            $d = $this->notificationData($n->data);

            return [
                'id' => $n->id,
                'type' => $d['type'] ?? null,
                'event' => $d['event'] ?? null,
                'severity' => $d['severity'] ?? 'info',
                'title' => $d['title'] ?? null,
                'ui' => $d['ui'] ?? [],
                'payload' => $d['payload'] ?? [],
                'text' => $d['text'] ?? '',
                'url' => $d['url'] ?? null,
                'from_name' => $d['from_name'] ?? $d['by_user_name'] ?? 'System',
                'to_name' => $user->selection_name,
                'created_at_human' => optional($n->created_at)->diffForHumans(),
            ];
        })->values();

        return response()->json([
            'items' => $items,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page'    => $paginator->lastPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'has_more'     => $paginator->hasMorePages(),
                'next_page'    => $paginator->hasMorePages() ? $paginator->currentPage() + 1 : null,
            ],
        ]);
    }

    public function markRead(Request $request, string $id)
    {
        $user = $request->user();

        $n = $user->notifications()->where('id', $id)->firstOrFail();
        if (is_null($n->read_at)) {
            $n->markAsRead();
        }

        return response()->json(['ok' => true]);
    }

    public function readAll(Request $request)
    {
        $user = $request->user();
        $user->unreadNotifications->markAsRead();

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request, string $id)
    {
        $user = $request->user();

        $n = $user->notifications()->where('id', $id)->firstOrFail();
        $n->delete();

        return response()->json(['ok' => true]);
    }

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $prefs = $user->notification_prefs ?? [];

        // нормализуем
        $prefs = [
            'mute_all' => (bool)($prefs['mute_all'] ?? false),
            'muted_users' => array_values(array_unique(array_map('intval', $prefs['muted_users'] ?? []))),
            'muted_workorders' => array_values(array_unique(array_map('intval', $prefs['muted_workorders'] ?? []))),
        ];

        // список юзеров (без себя) — для UI
        $users = User::query()
            ->withoutReviewAccounts()
            ->where('id', '!=', $user->id)
            ->orderBy('name')
            ->get(['id', 'name', 'selection_name_order'])
            ->sortBy(fn (User $listedUser) => mb_strtolower($listedUser->selection_name))
            ->values()
            ->map(fn (User $listedUser) => [
                'id' => $listedUser->id,
                'name' => $listedUser->selection_name,
            ]);

        return response()->json([
            'ok' => true,
            'prefs' => $prefs,
            'users' => $users,
        ]);
    }

    public function save(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'mute_all' => ['boolean'],
            'muted_users' => ['array'],
            'muted_users.*' => ['integer', 'exists:users,id'],
            'muted_workorders' => ['array'],
            'muted_workorders.*' => ['integer'],
        ]);

        // нельзя замьютить самого себя
        if (!empty($data['muted_users']) && in_array($user->id, $data['muted_users'], true)) {
            $data['muted_users'] = array_values(array_diff($data['muted_users'], [$user->id]));
        }

        // нормализация
        $data['mute_all'] = (bool)($data['mute_all'] ?? false);
        $data['muted_users'] = array_values(array_unique(array_map('intval', $data['muted_users'] ?? [])));
        $data['muted_workorders'] = array_values(array_unique(array_map('intval', $data['muted_workorders'] ?? [])));

        $user->notification_prefs = $data;
        $user->save();

        return response()->json([
            'ok' => true,
            'prefs' => $user->notification_prefs,
        ]);
    }

    // delete ALL notifications
    public function deleteAll(Request $request)
    {
        $request->user()
            ->notifications()
            ->delete();

        return response()->json([
            'ok' => true
        ]);
    }

    private function notificationData(mixed $raw): array
    {
        $data = is_array($raw) ? $raw : (json_decode((string) $raw, true) ?: []);
        if (($data['type'] ?? null) === 'marketing_file') {
            $workorderId = filter_var(data_get($data, 'ui.workorder_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $fileId = filter_var(data_get($data, 'ui.marketing_wo_file_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($workorderId && $fileId) {
                $data['url'] = route('marketing.workorders.files.open', [$workorderId, $fileId]);
            }
        }

        return $this->withWorkorderMeta($data);
    }

    private function withWorkorderMeta(array $data): array
    {
        $workorderId = data_get($data, 'ui.workorder.id') ?? data_get($data, 'payload.workorder_id');
        $workorderNo = data_get($data, 'ui.workorder.no')
            ?? data_get($data, 'payload.workorder_no')
            ?? data_get($data, 'payload.workorder_number');
        $ownerName = data_get($data, 'ui.workorder.owner_name')
            ?? data_get($data, 'ui.workorder.user_name')
            ?? data_get($data, 'payload.workorder_user_name')
            ?? data_get($data, 'payload.workorder_owner_name');
        $unitPartNumber = data_get($data, 'ui.workorder.unit_part_number');

        if ($this->filledValue($workorderNo) && $this->filledValue($ownerName) && $this->filledValue($unitPartNumber)) {
            return $data;
        }

        $meta = $this->findWorkorderMeta($workorderId, $workorderNo);
        if (! $meta) {
            return $data;
        }

        $data['ui']['workorder']['id'] = $meta['id'];
        $data['ui']['workorder']['no'] = $meta['no'];
        $data['ui']['workorder']['unit_part_number'] = $this->filledValue($unitPartNumber)
            ? trim((string) $unitPartNumber)
            : $meta['unit_part_number'];
        $data['ui']['workorder']['owner_name'] = $this->filledValue($ownerName)
            ? trim((string) $ownerName)
            : $meta['owner_name'];

        $data['payload']['workorder_id'] = $meta['id'];
        $data['payload']['workorder_no'] = $meta['no'];
        $data['payload']['workorder_user_name'] = $data['ui']['workorder']['owner_name'];

        return $data;
    }

    private function findWorkorderMeta(mixed $id, mixed $number): ?array
    {
        $cacheKey = $this->filledValue($id)
            ? 'id:'.(int) $id
            : ($this->filledValue($number) ? 'no:'.trim((string) $number) : null);

        if (! $cacheKey) {
            return null;
        }

        if (array_key_exists($cacheKey, $this->workorderMetaCache)) {
            return $this->workorderMetaCache[$cacheKey];
        }

        $workorder = Workorder::withoutGlobalScope('exclude_drafts')
            ->with(['user', 'unit'])
            ->when($this->filledValue($id), fn ($query) => $query->whereKey((int) $id))
            ->when(! $this->filledValue($id), fn ($query) => $query->where('number', trim((string) $number)))
            ->first();

        $this->workorderMetaCache[$cacheKey] = $workorder ? [
            'id' => (int) $workorder->id,
            'no' => (string) $workorder->number,
            'owner_name' => trim((string) ($workorder->user?->selection_name ?? '')),
            'unit_part_number' => trim((string) ($workorder->unit?->part_number ?? '')),
        ] : null;

        return $this->workorderMetaCache[$cacheKey];
    }

    private function filledValue(mixed $value): bool
    {
        return $value !== null && trim((string) $value) !== '';
    }

}
