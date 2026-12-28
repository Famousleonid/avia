<?php

namespace App\Services;

use App\Models\DocumentCategory;
use App\Models\EcRegisterEntry;
use App\Models\EcRegisterRevision;
use App\Models\Workorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

final class EcDocumentLibrary
{
    public function fingerprint(string $path): string
    {
        $hash = is_file($path) && is_readable($path) ? hash_file('sha256', $path) : false;
        abort_if($hash === false, 422, 'The PDF could not be read.');

        return $hash;
    }

    /** The caller holds the EC row lock and scopes the query to Original or one revision. */
    public function duplicate(Builder $documents, string $direction, string $hash): ?Media
    {
        $candidates = (clone $documents)->where('custom_properties->direction', $direction)
            ->where(fn ($query) => $query->where('custom_properties->sha256', $hash)
                ->orWhereNull('custom_properties->sha256'))->get();
        foreach ($candidates as $media) {
            $known = $media->getCustomProperty('sha256');
            // Older revision attachments have no fingerprint. Leave their metadata untouched.
            if ($known === null) {
                $known = $this->fingerprint($this->filePath($media));
            }
            if ($known === $hash) return $media;
        }

        return null;
    }

    public function duplicateMessage(string $direction): string
    {
        return 'This PDF already exists in '.EcRegisterEntry::DOCUMENT_GROUPS[$direction].'.';
    }

    public function checkDestination(Builder $documents, Media $media, string $direction): void
    {
        $hash = $media->getCustomProperty('sha256') ?? $this->fingerprint($this->filePath($media));
        abort_if($this->duplicate($documents, $direction, $hash) !== null, 409, $this->duplicateMessage($direction));
        $media->setCustomProperty('sha256', $hash);
    }

    public static function isEc(Media $media): bool
    {
        return $media->getCustomProperty('source') === EcRegisterEntry::DOCUMENT_SOURCE;
    }

    public static function isLink(Media $media): bool
    {
        return self::isEc($media) && (bool) $media->getCustomProperty('ec_file_id');
    }

    public static function woName(Media $media): string
    {
        if (!self::isEc($media)) {
            return $media->getCustomProperty('document_name') ?: $media->name ?: $media->file_name;
        }
        return $media->getCustomProperty('ec_display_name') ?: $media->getCustomProperty('original_name')
            ?: self::woFilename($media);
    }

    public static function woFilename(Media $media): string
    {
        if (!self::isEc($media)) return $media->file_name;
        $folder = $media->getCustomProperty('direction') === 'received' ? 'received-response' : 'document';
        return $folder.'-'.$media->id.'.pdf';
    }

    /** A link has an independent EC identity and no file in its Spatie directory. */
    public function filePath(Media $media): string
    {
        if (!self::isLink($media)) return $media->getPath();

        $source = Media::query()->where('model_type', (new Workorder)->getMorphClass())
            ->where('model_id', $media->model_id)->where('mime_type', 'application/pdf')
            ->whereNull('custom_properties->ec_file_id')
            ->where(fn ($q) => $q->where('collection_name', 'pdfs')
                ->orWhere(fn ($s) => $s->where('collection_name', 'quality')->where('disk', 'private')
                    ->whereNotNull('custom_properties->scan_import_id')))
            ->findOrFail($media->getCustomProperty('ec_file_id'));
        $path = $source->getPath();
        $expected = $media->getCustomProperty('sha256');
        abort_if($expected && $this->fingerprint($path) !== $expected, 409, 'The source PDF changed.');
        return $path;
    }

    public static function inUse(Media $media): bool
    {
        return $media->model_type === (new Workorder)->getMorphClass()
            && $media->mime_type === 'application/pdf' && !self::isLink($media)
            && Media::where('model_type', $media->model_type)->where('model_id', $media->model_id)
                ->where('custom_properties->ec_file_id', $media->id)->exists();
    }

    /** Called under the entry and WO locks. Never copy a scan or another attachment. */
    public function attach(Workorder $wo, Media|UploadedFile $file, string $name, string $filename, array $properties): Media
    {
        $source = $file instanceof Media ? $file : null;
        if (!$source) {
            $source = $this->matchingFile($wo, $properties['sha256']);
        }
        if (!$source) {
            return $wo->addMedia($file)->usingName($name)->usingFileName($filename)
                ->withCustomProperties($properties)->toMediaCollection('pdfs', 'private');
        }

        $properties['ec_file_id'] = $source->getCustomProperty('ec_file_id') ?: $source->id;
        $wo->media()->whereKey($properties['ec_file_id'])->lockForUpdate()->firstOrFail();
        $properties['library_media_id'] = $source->id;
        $properties['ec_display_name'] = $file instanceof Media ? $this->displayName($source) : $properties['original_name'];
        $link = new Media;
        $link->forceFill([
            'collection_name' => 'pdfs', 'name' => $name, 'file_name' => $filename,
            'mime_type' => 'application/pdf', 'size' => $source->size, 'disk' => 'private',
            'custom_properties' => $properties, 'manipulations' => [], 'generated_conversions' => [], 'responsive_images' => [],
        ]);
        $wo->media()->save($link);
        return $link;
    }

    private function matchingFile(Workorder $wo, string $hash): ?Media
    {
        $candidates = $wo->media()->where('mime_type', 'application/pdf')
            ->whereNull('custom_properties->ec_file_id')
            ->where(fn ($q) => $q->where('collection_name', 'pdfs')
                ->orWhere(fn ($s) => $s->where('collection_name', 'quality')->where('disk', 'private')
                    ->whereNotNull('custom_properties->scan_import_id')))
            ->where(fn ($q) => $q->where('custom_properties->sha256', $hash)->orWhereNull('custom_properties->sha256'))
            ->orderBy('id')->lockForUpdate()->get();
        return $candidates->first(fn ($m) => is_readable($m->getPath()) && $this->fingerprint($m->getPath()) === $hash);
    }

    /** Check only PDFs the uploader can see. A private sent package must not be discoverable. */
    public function hasVisiblePdf(Workorder $wo, UploadedFile $pdf, string $hash): bool
    {
        return $this->rows($wo)->contains(function ($row) use ($pdf, $hash) {
            $item = $row['media'];
            if ($item->mime_type !== 'application/pdf' || (int) $item->size !== $pdf->getSize()) return false;
            $known = $item->getCustomProperty('sha256');
            if ($known) return $known === $hash;
            $path = $this->filePath($item);
            return is_readable($path) && $this->fingerprint($path) === $hash;
        });
    }

    /** Only an explicit source id can associate a pre-link copy with a WO document. */
    private function identity(Media $media, Collection $items): int
    {
        if (self::isLink($media)) return (int) $media->getCustomProperty('ec_file_id');
        $old = $media->getCustomProperty('library_media_id');
        if ($old && self::isEc($media) && ($source = $items->get($old)) && !self::isEc($source)
            && is_readable($source->getPath()) && $media->getCustomProperty('sha256') === $this->fingerprint($source->getPath())) {
            return $source->id;
        }
        return $media->id;
    }

    /** Project the same visible document set for Main, TDR, the library and From WO. */
    public function rows(Workorder $wo, bool $scans = true): Collection
    {
        $view = Gate::allows('workorders.view', $wo);
        $items = $wo->media()->where('collection_name', 'pdfs')->orderBy('id')->get();
        if (!$view && !Gate::allows('ec.access')) $items = $items->reject(self::isEc(...));
        if ($scans && !$wo->is_draft && $view) {
            $items = $items->concat($wo->scanDocuments()->get());
        }
        $items = $items->keyBy('id');
        return $items->groupBy(fn ($m) => $this->identity($m, $items))
            ->map(function ($group) {
                $working = $group->reject(fn ($m) => self::isEc($m)
                    && !in_array($m->getCustomProperty('direction'), ['preparation','received'], true));
                $received = $working->last(fn ($m) => self::isEc($m) && $m->getCustomProperty('direction') === 'received');
                $media = $working->first(fn ($m) => !self::isEc($m)) ?? $received ?? $working->first();
                if (!$media) return null;
                return [
                    'media' => $media, 'received' => (bool) $received,
                    'attachments' => $group->filter(self::isEc(...))->values(),
                ];
            })->filter()->keyBy(fn ($row) => $row['media']->id);
    }

    public function pdfs(Workorder $wo): Collection
    {
        return $this->rows($wo, false)->map(fn ($row) => $row['media'])->values();
    }

    public function canRead(Media $media): bool
    {
        if (!self::isEc($media)) return true;
        if ($media->collection_name !== 'pdfs') return false;
        if (Gate::allows('ec.access')) return true;
        return in_array($media->getCustomProperty('direction'), ['preparation','received'], true)
            && Gate::allows('workorders.view', $media->model);
    }

    private function documents(Workorder $workorder): Collection
    {
        Gate::authorize('workorders.view', $workorder);
        return $this->rows($workorder)->filter(fn ($row) => $row['media']->mime_type === 'application/pdf'
            && $row['media']->size <= 51200 * 1024);
    }

    public function list(Workorder $workorder): array
    {
        $labels = DocumentCategory::libraryCategories(true)->pluck('name', 'key');

        $entries = EcRegisterEntry::query()->visible()->where('workorder_id', $workorder->id)
            ->with('revisions')->get()->keyBy('id');
        $revisions = $entries->flatMap->revisions->keyBy('id');
        return $this->documents($workorder)->sortKeysDesc()->values()->map(function ($row) use ($entries, $revisions, $labels) {
            $media = $row['media'];
            $links = [];
            foreach ($row['attachments'] as $attachment) {
                $revId = $attachment->getCustomProperty('ec_register_revision_id');
                $rev = $revId ? $revisions->get($revId) : null;
                $entry = $entries->get($rev?->entry_id ?? $attachment->getCustomProperty('ec_register_entry_id'));
                if (!$entry || ($revId && !$rev)) continue;
                $direction = $attachment->getCustomProperty('direction');
                $links[] = ['entry' => $entry->id, 'revision' => $rev?->id, 'direction' => $direction,
                    'label' => 'Sec '.$entry->form_line.' · '.($rev ? 'Rev. '.$rev->number : 'Original').' · '.
                        (EcRegisterEntry::DOCUMENT_GROUPS[$direction] ?? 'Uncategorized')];
            }
            return [
                'id' => $media->id,
                'name' => $this->displayName($media),
                'links' => $links,
                'category' => $media->collection_name === 'quality' ? 'Scans'
                    : ($labels[$media->getCustomProperty('doc_kind', 'general')] ?? 'General'),
                'date' => format_project_date($media->created_at),
            ];
        })->all();
    }

    public function file(Workorder $workorder, int $id): Media
    {
        $media = $this->documents($workorder)->get($id)['media'] ?? null;
        $path = $media ? $this->filePath($media) : null;
        if (!$path || !is_file($path) || !is_readable($path)) {
            throw ValidationException::withMessages(['library_pdf_id' => 'This PDF is unavailable in the selected Work Order library.']);
        }

        return $media;
    }

    public function displayName(Media $media): string
    {
        if (self::isEc($media)) return self::woName($media);
        return trim((string) $media->getCustomProperty('document_name')) ?: $this->originalName($media);
    }

    public function originalName(Media $media): string
    {
        return $media->getCustomProperty('original_name') ?: $media->file_name;
    }
}
