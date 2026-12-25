<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EcRegisterEntry;
use App\Models\TdrProcess;
use App\Models\EcRegisterRevision;
use App\Services\EcApprovalPresets;
use App\Services\EcDocumentLibrary;
use App\Services\EcRepairHold;
use App\Services\EcScrap;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

class EcRegisterRevisionController extends Controller
{
    public function index(int $entry)
    {
        $entry = EcRegisterEntry::query()->visible()->where('type', 'CONC')->findOrFail($entry);
        $revisions = $entry->revisions()->orderBy('number')->get();
        $documents = $entry->revisionDocuments()
            ->whereIn('custom_properties->ec_register_revision_id', $revisions->modelKeys())
            ->orderBy('id')->get()->groupBy(fn ($media) => $media->getCustomProperty('ec_register_revision_id'));
        $nextNumber = $this->nextRevisionNumber($entry);

        return response()->view('admin.ec.register.revisions', compact('entry', 'revisions', 'documents', 'nextNumber'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request, EcApprovalPresets $approvalPresets, EcDocumentLibrary $library, int $entry, ?int $revision = null)
    {
        if ($request->boolean('card') && $request->input('approval_choice') === '_clear_choice') {
            $request->merge(['approval_choice' => null, 'clear_approval_choice' => true]);
        }
        $dateOrder = $request->filled('sent_on') ? '|after_or_equal:sent_on' : '';
        $data = $request->validate([
            'approval_number' => 'nullable|string|max:100',
            'sent_on' => 'nullable|date_format:Y-m-d',
            'issue_date' => 'nullable|date_format:Y-m-d',
            'received_on' => 'nullable|date_format:Y-m-d'.$dateOrder,
            'notes' => 'nullable|string|max:4000',
            'ec_fee' => EcRegisterEntry::FEE_RULES,
            'clear_approval_choice' => 'nullable|boolean|prohibits:approval_choice',
            'creation_token' => $revision === null ? 'required|uuid' : 'prohibited',
            'version' => $revision === null ? 'prohibited' : 'required|integer|min:1',
            'workorder_id' => 'sometimes|required|integer|min:1',
            'library_pdf_id' => 'sometimes|required|integer|min:1',
            'direction' => 'required_with:library_pdf_id|in:preparation,send,received',
            'preparation' => 'sometimes|array|max:10',
            'send' => 'sometimes|array|max:10',
            'received' => 'sometimes|array|max:10',
            'preparation.*' => 'file|mimes:pdf|mimetypes:application/pdf|max:51200',
            'send.*' => 'file|mimes:pdf|mimetypes:application/pdf|max:51200',
            'received.*' => 'file|mimes:pdf|mimetypes:application/pdf|max:51200',
        ]);
        $choice = $approvalPresets->selected($request);
        $clearingChoice = $request->boolean('clear_approval_choice');

        $uploaded = [];
        $warnings = [];
        try {
            $saved = DB::transaction(function () use ($request, $library, $entry, $revision, $data, $choice, $clearingChoice, &$uploaded, &$warnings): EcRegisterRevision {
                $entry = EcRegisterEntry::query()->visible()->where('type', 'CONC')->lockForUpdate()->findOrFail($entry);
                $workorder = $entry->workorder()->lockForUpdate()->first();
                abort_unless($workorder && ($revision !== null || $entry->canAddRevision()), 422,
                    'Link this concession to the exact EC process before adding a revision.');
                abort_if(isset($data['workorder_id']) && (int) $data['workorder_id'] !== $workorder->id, 409,
                    'The linked Work Order changed. Reopen the concession before attaching a PDF.');

                if ($revision === null) {
                    $previous = $entry->revisions()->withTrashed()->where('creation_token', $data['creation_token'])->first();
                    if ($previous) {
                        return $previous;
                    }
                    abort_unless(TdrProcess::query()->whereKey($entry->tdr_process_id)
                        ->whereHas('tdr', fn ($tdr) => $tdr->where('workorder_id', $workorder->id))
                        ->whereHas('processName', fn ($process) => $process->whereIdentityName('EC'))->exists(), 422,
                        'Link this concession to the exact EC process before adding a revision.');
                    $record = $entry->revisions()->make();
                    $record->number = $this->nextRevisionNumber($entry);
                    $record->creation_token = $data['creation_token'];
                } else {
                    $record = $entry->revisions()->findOrFail($revision);
                    abort_if($record->version !== (int) $data['version'], 409, 'The revision changed. Reload it before saving.');
                }

                $previousDecision = EcScrap::denial($entry, $record);
                $record->fill(Arr::only($data, ['approval_number', 'sent_on', 'issue_date', 'received_on', 'notes', 'ec_fee']));
                if ($choice !== null || $clearingChoice) {
                    $record->approval_choice = $choice;
                }
                if ($record->sent_on && $record->received_on && $record->received_on->lt($record->sent_on)) {
                    throw ValidationException::withMessages(['received_on' => 'Received Date cannot be earlier than Sent Date.']);
                }
                if (($record->approval_choice['action'] ?? null) === 'approved') {
                    validator($record->only(['approval_number', 'received_on']), [
                        'approval_number' => 'required', 'received_on' => 'required',
                    ])->validate();
                }
                EcRepairHold::guardDecision($entry, $record);
                if ($revision === null) $record->save();
                $documents = $entry->revisionDocuments()->where('custom_properties->ec_register_revision_id', $record->id);
                foreach (EcRegisterEntry::DOCUMENT_DIRECTIONS as $direction => $label) {
                    $name = 'EC Sec '.$entry->form_line.' Rev '.$record->number.' '.$label;
                    $properties = [
                        'source' => EcRegisterEntry::DOCUMENT_SOURCE,
                        'doc_kind' => EcRegisterEntry::DOCUMENT_CATEGORY,
                        'ec_register_revision_id' => $record->id,
                        'direction' => $direction,
                        'document_name' => $name,
                    ];
                    $files = $request->file($direction, []);
                    if (isset($data['library_pdf_id']) && $direction === $data['direction']) {
                        $files[] = $library->file($workorder, $data['library_pdf_id']);
                    }
                    foreach ($files as $file) {
                        $source = $file instanceof Media ? $file : null;
                        $path = $source ? $library->filePath($source) : $file->getPathname();
                        $hash = $library->fingerprint($path);
                        if ($library->duplicate($documents, $direction, $hash)) {
                            $warnings[$direction] = $library->duplicateMessage($direction);
                            continue;
                        }

                        $uploaded[] = $library->attach($workorder, $file, $name, $name.'.pdf', $properties + [
                                'sha256' => $hash,
                                'original_name' => $source ? $library->originalName($source) : $file->getClientOriginalName(),
                            ]);
                    }
                }
                if ($revision !== null) {
                    if ($warnings && !$uploaded && !$record->isDirty()) return $record;
                    $record->version++;
                    $record->save();
                }
                $entry->recordEvent($revision === null ? 'Revision created' : 'Revision updated', [
                    'revision_id' => $record->id, 'number' => $record->number,
                    'fields' => $record->only(['approval_number', 'approval_choice', 'sent_on', 'issue_date', 'received_on', 'notes', 'ec_fee']),
                    'media_ids' => array_map(fn ($media) => $media->id, $uploaded),
                ], $request->user());

                EcRepairHold::notify($entry, $record, $previousDecision, $request->user());
                return $record;
            });
        } catch (Throwable $error) {
            foreach ($uploaded as $media) {
                if (EcDocumentLibrary::isLink($media)) continue;
                Storage::disk($media->disk)->delete($media->getPathRelativeToRoot());
            }
            throw $error;
        }

        $warning = implode(' ', $warnings);
        if ($request->boolean('card_attachment')) {
            return response()->json([
                'version' => $saved->version,
                'documents' => array_map(EcRegisterEntry::worksheetDocumentLink(...), $uploaded),
            ] + ($warning ? ['duplicate' => true, 'message' => $warning] : []));
        }
        $prompt = !$saved->trashed() && ($saved->wasRecentlyCreated || $saved->wasChanged(['approval_number', 'approval_choice']))
            ? \App\Services\EcScrap::prompt(EcRegisterEntry::findOrFail($entry), $saved->fresh()) : null;
        if ($request->boolean('card')) {
            $target = [
                'entry' => $entry, 'revision' => $saved->trashed() ? null : $saved->id,
                'card_window' => $request->boolean('card_window') ? 1 : null,
                'worksheet_query' => $request->input('worksheet_query'),
            ];
            if ($request->expectsJson() && $request->boolean('card_continue')) {
                return response()->json(['saved' => true, 'url' => route('ec.register.edit', $target)]);
            }

            return redirect()->route('ec.register.edit', $target)->with('ec_notice', $warning ?: 'Revision saved.');
        }

        $response = $this->index($entry);
        if ($warning) $response->header('X-EC-PDF-Warning', $warning);
        if ($prompt) {
            // The worksheet only directs the operator to the card. Keep operation lists out of response headers.
            unset($prompt['work']);
            $response->header('X-EC-Scrap', rawurlencode(json_encode($prompt, JSON_THROW_ON_ERROR)));
        }

        return $response;
    }

    public function destroy(Request $request, int $entry, int $revision)
    {
        $confirmed = $request->validate(['version' => 'required|integer|min:1', 'pdf_count' => 'required|integer|min:0']);

        $deleted = DB::transaction(function () use ($request, $entry, $revision, $confirmed): bool {
            $entry = EcRegisterEntry::query()->visible()->where('type', 'CONC')->lockForUpdate()->findOrFail($entry);
            $record = $entry->revisions()->withTrashed()->findOrFail($revision);
            abort_if($entry->tdrProcess?->tdr?->isScrapped(), 422, 'This revision belongs to the scrap history.');
            if ($entry->tdrProcess?->tdrs_id) EcRepairHold::assertReleased($entry->tdrProcess->tdrs_id);
            if ($record->trashed()) {
                return true;
            }
            \App\Services\EcOemCorrection::guardHistory($entry, $record->id);

            $documents = $entry->revisionDocuments()->where('custom_properties->ec_register_revision_id', $record->id)
                ->lockForUpdate()->get();
            abort_if($record->version !== (int) $confirmed['version'] || $documents->count() > (int) $confirmed['pdf_count'],
                409, 'The revision or its PDFs changed. Reopen the revision before deleting it.');

            // Check external references before removing any physical file. Remove local links first.
            $sources = $documents->reject(EcDocumentLibrary::isLink(...));
            foreach ($sources as $source) {
                abort_if($entry->workorder->media()->where('custom_properties->ec_file_id', $source->id)
                    ->whereNotIn('id', $documents->modelKeys())->exists(), 409, 'This PDF is still in use. Detach its links first.');
            }
            $removed = [];
            foreach ($documents->sortBy(fn ($item) => !EcDocumentLibrary::isLink($item)) as $document) {
                if (!$this->removeDocument($document)) {
                    // Commit any completed removals so a retry can process the remaining PDFs.
                    $entry->recordEvent('Revision PDF removal incomplete', [
                        'revision_id' => $record->id, 'number' => $record->number, 'media_ids' => $removed,
                    ], $request->user());

                    return false;
                }
                $removed[] = $document->id;
            }

            $numberReleased = $this->canReleaseRevisionNumber($entry, $record);
            if ($numberReleased) {
                $record->number_released = true;
                $record->save();
            }
            $entry->recordEvent('Revision deleted', [
                'revision_id' => $record->id, 'number' => $record->number, 'workorder_id' => $entry->workorder_id,
                'form_line' => $entry->form_line, 'media_ids' => $removed, 'reason' => 'Entered in error',
                'number_released' => $numberReleased,
            ], $request->user());
            $record->delete();

            return true;
        });

        abort_unless($deleted, 503, 'Some PDFs could not be removed. The revision is still open. Try deleting it again.');

        return $this->index($entry);
    }

    public function destroyDocument(Request $request, int $entry, int $revision, int $document)
    {
        $version = $request->validate(['version' => 'required|integer|min:1'])['version'];

        return DB::transaction(function () use ($request, $entry, $revision, $document, $version) {
            $entry = EcRegisterEntry::query()->visible()->where('type', 'CONC')
                ->whereHas('workorder')->lockForUpdate()->findOrFail($entry);
            $record = $entry->revisions()->findOrFail($revision);
            $media = $entry->revisionDocuments()->where('custom_properties->ec_register_revision_id', $record->id)
                ->where('mime_type', 'application/pdf')->lockForUpdate()->findOrFail($document);
            abort_if($record->version !== (int) $version, 409, 'The revision changed. Reopen it before deleting a PDF.');
            \App\Services\EcOemCorrection::guardEvidence($entry, $media->id);
            abort_unless($this->removeDocument($media), 503, 'The PDF could not be removed. Try again.');

            $record->increment('version');
            $entry->recordEvent(EcDocumentLibrary::isLink($media) ? 'Revision PDF detached' : 'Revision PDF deleted', [
                'revision_id' => $record->id,
                'number' => $record->number,
                'media_id' => $media->id,
                'name' => $media->getCustomProperty('original_name') ?: $media->name,
                'direction' => $media->getCustomProperty('direction'),
            ], $request->user());

            return response()->json(['version' => $record->version]);
        });
    }

    private function nextRevisionNumber(EcRegisterEntry $entry): int
    {
        return (int) $entry->revisions()->withTrashed()->max('reserved_number') + 1;
    }

    private function canReleaseRevisionNumber(EcRegisterEntry $entry, EcRegisterRevision $revision): bool
    {
        if ($revision->sent_on || $revision->received_on || $revision->number + 1 !== $this->nextRevisionNumber($entry)) {
            return false;
        }

        return !$entry->events()->whereIn('action', ['Revision created', 'Revision updated'])
            ->where('details->revision_id', $revision->id)
            ->where(fn ($dates) => $dates->whereNotNull('details->fields->sent_on')
                ->orWhereNotNull('details->fields->received_on'))
            ->exists();
    }

    private function removeDocument(Media $media): bool
    {
        if (EcDocumentLibrary::isLink($media)) return $media->delete() === true;
        abort_if(EcDocumentLibrary::inUse($media), 409, 'This PDF is still in use. Detach its links first.');
        try {
            $disk = Storage::disk($media->disk);
            $path = $media->getPathRelativeToRoot();
            if ($disk->exists($path) && !$disk->delete($path)) {
                return false;
            }
        } catch (Throwable $error) {
            report($error);

            return false;
        }

        return $media->delete() === true;
    }
}
