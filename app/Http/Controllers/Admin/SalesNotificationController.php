<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Workorder;
use App\Services\SalesNotificationFeed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SalesNotificationController extends Controller
{
    public function __construct(private SalesNotificationFeed $feed) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category' => ['sometimes', 'required', Rule::in(array_keys(SalesNotificationFeed::CATEGORIES))],
        ]);

        $category = $data['category'] ?? null;
        $categories = $this->feed->lists($request->user()->id, $category);

        return response()->json($category === null ? $categories : $categories[$category]);
    }

    public function markRead(Request $request, int $notice): Response
    {
        $this->requireNotification($notice);
        $this->feed->markRead($request->user()->id, $notice);

        return response()->noContent();
    }

    public function destroy(Request $request, int $notice): Response
    {
        $this->requireNotification($notice);
        $this->feed->clear($request->user()->id, $notice);

        return response()->noContent();
    }

    public function clearCategory(Request $request): Response
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(array_keys(SalesNotificationFeed::CATEGORIES))],
            'through_id' => ['required', 'integer', 'min:1'],
        ]);
        $this->feed->clearCategory($request->user()->id, $data['category'], (int) $data['through_id']);

        return response()->noContent();
    }

    public function storeUrgent(Request $request): Response
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:90'],
            'message' => ['required', 'string', 'max:600'],
            'workorder_number' => ['nullable', 'integer', 'min:1', Rule::exists('workorders', 'number')
                ->where('is_draft', false)->whereNull('deleted_at')],
        ]);
        $workorder = isset($data['workorder_number'])
            ? Workorder::where('number', $data['workorder_number'])->firstOrFail()
            : null;
        $this->feed->publishUrgent($request->user(), $data['subject'], $data['message'], $workorder);

        return response()->noContent(201);
    }

    private function requireNotification(int $notice): void
    {
        abort_unless(DB::table('sales_notifications')->where('id', $notice)->exists(), 404);
    }
}
