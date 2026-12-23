<?php

namespace App\Services;

use App\Models\DocumentCategory;
use App\Models\EcRegisterEntry;
use App\Models\Workorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;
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
            if ($known === null && is_readable($media->getPath())) {
                $known = $this->fingerprint($media->getPath());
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
        $hash = $media->getCustomProperty('sha256') ?? $this->fingerprint($media->getPath());
        abort_if($this->duplicate($documents, $direction, $hash) !== null, 409, $this->duplicateMessage($direction));
        $media->setCustomProperty('sha256', $hash);
    }

    private function documents(Workorder $workorder): MorphMany
    {
        Gate::authorize('workorders.view', $workorder);

        return $workorder->media()->where('mime_type', 'application/pdf')->where('size', '<=', 51200 * 1024)
            ->where(fn ($query) => $query->where('collection_name', 'pdfs')
                ->orWhere(fn ($scans) => $scans->where('collection_name', 'quality')
                    ->where('disk', 'private')
                    ->whereNotNull('custom_properties->scan_import_id')));
    }

    public function list(Workorder $workorder): array
    {
        $labels = DocumentCategory::libraryCategories(true)->pluck('name', 'key');

        return $this->documents($workorder)->latest()->orderByDesc('id')->get()->map(fn (Media $media) => [
            'id' => $media->id,
            'name' => $this->displayName($media),
            'category' => $media->collection_name === 'quality' ? 'Scans'
                : ($labels[$media->getCustomProperty('doc_kind', 'general')] ?? 'General'),
            'date' => format_project_date($media->created_at),
        ])->all();
    }

    public function file(Workorder $workorder, int $id): Media
    {
        $media = $this->documents($workorder)->find($id);
        if (!$media || !is_file($media->getPath()) || !is_readable($media->getPath())) {
            throw ValidationException::withMessages(['library_pdf_id' => 'This PDF is unavailable in the selected Work Order library.']);
        }

        return $media;
    }

    public function displayName(Media $media): string
    {
        return trim((string) $media->getCustomProperty('document_name')) ?: $this->originalName($media);
    }

    public function originalName(Media $media): string
    {
        return $media->getCustomProperty('original_name') ?: $media->file_name;
    }
}
