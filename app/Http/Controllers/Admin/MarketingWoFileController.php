<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MarketingWoFile;
use App\Models\MarketingWoFileRead;
use App\Models\User;
use App\Models\Workorder;
use App\Notifications\NewMessageNotification;
use App\Services\MarketingWoFileActivity;
use App\Services\SalesNotificationFeed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MarketingWoFileController extends Controller
{
    public function __construct(private MarketingWoFileActivity $audit) {}

    public function index(Workorder $workorder): JsonResponse
    {
        abort_if($workorder->is_draft, 404);

        return response()->json($this->readWorkspacePayload($workorder));
    }

    public function store(Request $request, Workorder $workorder, SalesNotificationFeed $feed): JsonResponse
    {
        abort_if($workorder->is_draft, 404);

        $data = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:10'],
            'files.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,csv,txt', 'max:10240'],
            'category' => ['required', Rule::in(array_keys(MarketingWoFile::CATEGORIES))],
            'display_name' => ['nullable', 'string', 'max:255'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'recipient_ids' => ['nullable', 'array', 'max:50'],
            'recipient_ids.*' => ['integer', 'distinct', 'exists:users,id'],
            'send_email' => ['nullable', 'boolean'],
        ]);

        $uploads = $request->file('files', []);
        if (! is_array($uploads)) {
            $uploads = [$uploads];
        }

        $sendEmail = (bool) ($data['send_email'] ?? false);
        $recipients = $this->resolveRecipients($data['recipient_ids'] ?? [], $sendEmail);

        $createdFiles = collect();

        try {
            foreach ($uploads as $upload) {
                $extension = strtolower((string) $upload->getClientOriginalExtension());
                $storedName = 'wo_' . $workorder->number . '_' . now()->format('Ymd_His') . '_' . Str::lower(Str::random(6));
                if ($extension !== '') {
                    $storedName .= '.' . $extension;
                }

                $media = $workorder->addMedia($upload)
                    ->usingFileName($storedName)
                    ->withCustomProperties(['original_file_name' => $upload->getClientOriginalName()])
                    ->toMediaCollection(MarketingWoFile::COLLECTION, 'private');

                try {
                    $marketingFile = DB::transaction(function () use ($workorder, $media, $upload, $data, $recipients, $sendEmail, $uploads) {
                        $isSingleUpload = count($uploads) === 1;
                        $displayName = $isSingleUpload ? trim((string) ($data['display_name'] ?? '')) : '';
                        $displayName = $displayName !== '' ? $displayName : $upload->getClientOriginalName();

                        $file = MarketingWoFile::query()->create([
                            'workorder_id' => $workorder->id,
                            'media_id' => $media->id,
                            'uploaded_by_user_id' => auth()->id(),
                            'category' => $data['category'],
                            'display_name' => $displayName,
                            'comment' => trim((string) ($data['comment'] ?? '')) ?: null,
                            'version_group' => (string) Str::uuid(),
                            'version_number' => 1,
                        ]);

                        $this->addRecipients($file, $recipients, $sendEmail);

                        return $file;
                    });
                } catch (\Throwable $exception) {
                    $media->delete();
                    throw $exception;
                }

                $createdFiles->push($marketingFile);
            }

            DB::transaction(fn () => $createdFiles->each(fn ($file) => $feed->publishFile($workorder, $file)));
        } catch (\Throwable $exception) {
            foreach ($createdFiles as $createdFile) {
                $createdFile->media?->delete();
                $createdFile->forceDelete();
            }
            throw $exception;
        }

        foreach ($createdFiles as $createdFile) {
            $this->sendDatabaseNotifications($createdFile, $recipients);
            $this->recordRecipientActivity($createdFile, $recipients, $sendEmail, 'created', 'Marketing WO file uploaded');
        }

        return response()->json($this->readWorkspacePayload($workorder) + [
            'uploaded_file_ids' => $createdFiles->pluck('id')->all(),
        ], 201);
    }

    public function notifyRecipients(Request $request, Workorder $workorder): JsonResponse
    {
        abort_if($workorder->is_draft, 404);
        $data = $request->validate([
            'file_ids' => ['required', 'array', 'min:1', 'max:100'],
            'file_ids.*' => ['integer', 'distinct'],
            'recipient_ids' => ['required', 'array', 'min:1', 'max:50'],
            'recipient_ids.*' => ['integer', 'distinct', 'exists:users,id'],
            'send_email' => ['nullable', 'boolean'],
        ]);
        $sendEmail = (bool) ($data['send_email'] ?? false);
        $recipients = $this->resolveRecipients($data['recipient_ids'], $sendEmail);

        $deliveries = DB::transaction(function () use ($data, $workorder, $recipients, $sendEmail): array {
            $files = $workorder->marketingFiles()->whereKey($data['file_ids'])
                ->where('uploaded_by_user_id', auth()->id())->orderBy('id')->lockForUpdate()->get();
            abort_unless($files->count() === count($data['file_ids']), 404);

            return $files->map(fn (MarketingWoFile $file) => [$file, $this->addRecipients($file, $recipients, $sendEmail)])->all();
        }, 3);

        foreach ($deliveries as [$file, $added]) {
            if ($added->isEmpty()) {
                continue;
            }
            $this->sendDatabaseNotifications($file, $added);
            $this->recordRecipientActivity($file, $added, $sendEmail, 'notifications_requested', 'Marketing WO file recipients notified');
        }

        $files = $workorder->marketingFiles()->with(['media', 'uploader', 'recipients.user'])->latest()->get();

        return response()->json($this->workspacePayload($workorder, $files));
    }

    public function open(Workorder $workorder, MarketingWoFile $marketingWoFile): BinaryFileResponse
    {
        $response = $this->isPreviewable((string) $marketingWoFile->media?->mime_type)
            ? $this->preview($workorder, $marketingWoFile)
            : $this->download($workorder, $marketingWoFile);

        $this->markRead([$marketingWoFile->id], (int) auth()->id());

        return $response;
    }

    public function preview(Workorder $workorder, MarketingWoFile $marketingWoFile): BinaryFileResponse
    {
        $this->ensureBelongsToWorkorder($workorder, $marketingWoFile);
        $media = $marketingWoFile->media;
        abort_unless($media && $this->isPreviewable((string) $media->mime_type), 404);
        abort_unless(is_file($media->getPath()), 404);

        return response()->file($media->getPath(), ['Content-Type' => $media->mime_type]);
    }

    public function download(Workorder $workorder, MarketingWoFile $marketingWoFile): BinaryFileResponse
    {
        $this->ensureBelongsToWorkorder($workorder, $marketingWoFile);
        $media = $marketingWoFile->media;
        abort_unless($media && is_file($media->getPath()), 404);

        return response()->download($media->getPath(), $marketingWoFile->display_name);
    }

    public function destroy(Workorder $workorder, MarketingWoFile $marketingWoFile): JsonResponse
    {
        $this->ensureBelongsToWorkorder($workorder, $marketingWoFile);
        $user = auth()->user();
        abort_unless($user && ((int) $marketingWoFile->uploaded_by_user_id === (int) $user->id || $user->isSystemAdmin()), 403);

        $this->audit->record($marketingWoFile, 'deleted', 'Marketing WO file deleted', $user);
        $marketingWoFile->delete();

        return response()->json(['ok' => true] + $this->readWorkspacePayload($workorder));
    }

    private function readWorkspacePayload(Workorder $workorder): array
    {
        $files = $workorder->marketingFiles()->with(['media', 'uploader', 'recipients.user'])->latest()->get();
        $this->markRead($files->pluck('id')->all(), (int) auth()->id());

        return $this->workspacePayload($workorder, $files);
    }

    private function workspacePayload(Workorder $workorder, $files): array
    {
        $workorder->loadMissing('media');
        $productionMedia = $workorder->media->reject(fn ($media) => $media->collection_name === MarketingWoFile::COLLECTION);

        return [
            'workorder' => [
                'id' => $workorder->id,
                'number_label' => 'W' . $workorder->number,
            ],
            'categories' => MarketingWoFile::CATEGORIES,
            'manager_files' => $files->map(fn (MarketingWoFile $file) => $this->filePayload($workorder, $file))->values(),
            'summary' => [
                'manager_count' => $files->count(),
                'unread_count' => 0,
                'production_image_count' => $productionMedia->filter(fn ($media) => str_starts_with((string) $media->mime_type, 'image/'))->count(),
                'production_pdf_count' => $productionMedia->filter(fn ($media) => str_contains((string) $media->mime_type, 'pdf'))->count(),
            ],
            'production' => [
                'photos_url' => route('workorders.photos', $workorder->id),
                'pdfs_url' => route('workorders.pdfs', $workorder->id),
            ],
            'urls' => [
                'upload' => route('marketing.workorders.files.store', $workorder),
                'notify' => route('marketing.workorders.files.notify', $workorder),
            ],
        ];
    }

    private function filePayload(Workorder $workorder, MarketingWoFile $file): array
    {
        $media = $file->media;
        $emailRecipients = $file->recipients->where('email_requested', true);
        $sentCount = $emailRecipients->whereNotNull('email_sent_at')->count();
        $pendingCount = $emailRecipients->whereNull('email_sent_at')->count();
        $allRecipientNames = $file->recipients->map(fn ($recipient) => $recipient->user?->selection_name)->filter()->values();

        $notificationLabel = 'Not sent';
        if ($allRecipientNames->isNotEmpty() && $emailRecipients->isEmpty()) {
            $notificationLabel = 'In-app only';
        } elseif ($sentCount > 0 && $pendingCount === 0) {
            $notificationLabel = 'Email sent to ' . $sentCount;
        } elseif ($pendingCount > 0) {
            $notificationLabel = 'Email pending for ' . $pendingCount;
        }

        return [
            'id' => $file->id,
            'display_name' => $file->display_name,
            'original_name' => (string) ($media?->getCustomProperty('original_file_name') ?: $media?->file_name),
            'category' => $file->category,
            'category_label' => $file->categoryLabel(),
            'comment' => (string) ($file->comment ?? ''),
            'uploader_name' => $file->uploader?->selection_name ?: 'System',
            'uploaded_at' => trim((string) format_project_date($file->created_at) . ' ' . $file->created_at?->format('H:i')),
            'size_label' => $this->fileSizeLabel((int) ($media?->size ?? 0)),
            'mime_type' => (string) ($media?->mime_type ?? ''),
            'is_previewable' => $media ? $this->isPreviewable((string) $media->mime_type) : false,
            'recipients' => $allRecipientNames,
            'notification_label' => $notificationLabel,
            'can_delete' => (int) $file->uploaded_by_user_id === (int) auth()->id() || auth()->user()?->isSystemAdmin(),
            'urls' => [
                'preview' => route('marketing.workorders.files.preview', [$workorder, $file]),
                'download' => route('marketing.workorders.files.download', [$workorder, $file]),
                'delete' => route('marketing.workorders.files.destroy', [$workorder, $file]),
            ],
        ];
    }

    private function resolveRecipients(array $ids, bool $sendEmail): Collection
    {
        $recipientIds = collect($ids)->map(fn ($id) => (int) $id)->unique()->values();
        $recipients = User::query()->withoutReviewAccounts()->with(['role', 'featureAccesses'])
            ->whereIn('id', $recipientIds)->whereNotNull('email')->get()
            ->filter(fn (User $user): bool => Gate::forUser($user)->allows('feature.marketing'))->values();

        if ($recipients->count() !== $recipientIds->count()) {
            throw ValidationException::withMessages([
                'recipient_ids' => 'Select only active users with Marketing access and an email address.',
            ]);
        }
        if ($sendEmail && $recipients->isEmpty()) {
            throw ValidationException::withMessages([
                'recipient_ids' => 'Select at least one recipient before enabling email notification.',
            ]);
        }

        return $recipients;
    }

    private function addRecipients(MarketingWoFile $file, Collection $recipients, bool $sendEmail): Collection
    {
        return $recipients->filter(fn (User $recipient) => $file->recipients()->firstOrCreate(
            ['user_id' => $recipient->id],
            ['email_requested' => $sendEmail, 'email_next_attempt_at' => $sendEmail ? now() : null],
        )->wasRecentlyCreated)->values();
    }

    private function recordRecipientActivity(MarketingWoFile $file, Collection $recipients, bool $sendEmail, string $event, string $description): void
    {
        $rows = $file->recipients()->with('user')->whereIn('user_id', $recipients->pluck('id'))->get();
        $this->audit->record($file, $event, $description, auth()->user(), [
            'email_requested' => $sendEmail,
            'recipients' => $rows->map(fn ($recipient) => [
                'user_id' => $recipient->user_id,
                'name' => $recipient->user?->selection_name,
                'in_app_notified' => $recipient->notified_at !== null,
            ])->all(),
        ]);
    }

    private function sendDatabaseNotifications(MarketingWoFile $file, Collection $recipients): void
    {
        $file->loadMissing(['workorder', 'uploader']);
        $workorder = $file->workorder;
        $actor = $file->uploader;
        $url = route('marketing.workorders.files.open', [$workorder, $file]);

        foreach ($recipients as $recipient) {
            try {
                $recipient->notify(new NewMessageNotification(
                    fromUserId: (int) ($actor?->id ?? 0),
                    fromName: $actor?->selection_name ?: 'System',
                    text: 'W' . $workorder->number . ': ' . $file->display_name . ' was added to Marketing Files.',
                    url: $url,
                    type: 'marketing_file',
                    event: 'uploaded',
                    ui: ['workorder_id' => $workorder->id, 'marketing_wo_file_id' => $file->id],
                    severity: 'info',
                    title: 'New Marketing WO file',
                ));
                $file->recipients()->where('user_id', $recipient->id)->update(['notified_at' => now()]);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
    }

    private function markRead(array $fileIds, int $userId): void
    {
        if ($userId <= 0 || $fileIds === []) {
            return;
        }

        foreach ($fileIds as $fileId) {
            MarketingWoFileRead::query()->updateOrCreate(
                ['marketing_wo_file_id' => $fileId, 'user_id' => $userId],
                ['read_at' => now()]
            );
        }
    }

    private function ensureBelongsToWorkorder(Workorder $workorder, MarketingWoFile $file): void
    {
        abort_unless((int) $file->workorder_id === (int) $workorder->id, 404);
    }

    private function isPreviewable(string $mime): bool
    {
        return str_starts_with($mime, 'image/')
            || $mime === 'application/pdf'
            || str_starts_with($mime, 'text/');
    }

    private function fileSizeLabel(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1024 * 1024) {
            return number_format($bytes / 1024, 1) . ' KB';
        }

        return number_format($bytes / (1024 * 1024), 1) . ' MB';
    }
}
