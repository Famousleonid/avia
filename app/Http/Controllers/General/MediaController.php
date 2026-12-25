<?php

namespace App\Http\Controllers\General;

use App\Services\EcDocumentLibrary;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Workorder;
use App\Services\Media\MobileLandscapePhotoProcessor;
use App\Services\Media\WorkorderPhotoStorageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

class MediaController extends Controller
{
    public function __construct(
        private MobileLandscapePhotoProcessor $landscapePhotoProcessor,
        private WorkorderPhotoStorageService $photoStorage,
    ) {
    }

    public function store_avatar(Request $request, $id)
    {
        abort_unless($request->user()?->isSystemAdmin() || (int) $request->user()?->id === (int) $id, 403);

        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $user = User::findOrFail($id);
        $user->clearMediaCollection('avatar');
        $user->addMedia($request->file('avatar'))->toMediaCollection('avatar');

        return redirect()->route('profile.edit');
    }

    public function store_photo_workorders(Request $request, Workorder $workorder)
    {

        $category = $request->query('category', 'photos');

        $request->validate([
            'photos' => ['required', 'array', 'min:1'],
            'photos.*' => ['file', 'image', 'max:102400'],
        ]);

        if ($request->hasFile('photos')) {
            $photos = $this->landscapePhotoProcessor->prepareMany($request->file('photos'), 'photos');
            foreach ($photos as $photo) {
                $this->photoStorage->store($workorder, $photo, $category);
            }
        }

        // Формируем список загруженных файлов для фронта
        $uploadedPhotos = [];
        foreach ($workorder->getMedia($category) as $media) {
            if (EcDocumentLibrary::isEc($media)) continue;
            if (!$media->id) continue;

            $uploadedPhotos[] = [
                'id' => $media->id,
                'big_url' => route('image.show.big', [
                    'mediaId' => $media->id,
                    'modelId' => $workorder->id,
                    'mediaName' => $category
                ]),
                'thumb_url' => route('image.show.thumb', [
                    'mediaId' => $media->id,
                    'modelId' => $workorder->id,
                    'mediaName' => $category
                ]),
                'alt' => $media->name ?? 'Photo',
            ];
        }

        // Ответ для JS
        return response()->json([
            'success' => true,
            'photos' => $uploadedPhotos,
            'photo_count' => count($uploadedPhotos),
        ]);
    }

    public function delete_photo($id)
    {
        $media = Media::findOrFail($id);
        abort_if($media->getCustomProperty('source') === \App\Models\EcRegisterEntry::DOCUMENT_SOURCE, 403);
        $media->delete();

        return response()->json(['success' => true]);
    }

    protected function mobile_store_avatar(Request $request, $id)
    {
        $user = User::find($id);
        $file = $request->File('avatar');
        $size = $request->File('avatar')->getSize();

        if ($request->hasFile('avatar')) {
            $user->clearMediaCollection('avatar');
            $user->addMedia($file)->toMediaCollection('avatar');
        }

        return redirect()->route('mobile.profile');
    }

    public function showThumb($mediaId, $modelId, $mediaName)
    {
        $media = Media::findOrFail($mediaId);
        $noStore = $media->model_type === (new Workorder())->getMorphClass();
        if (!$media->mime_type || !str_starts_with($media->mime_type, 'image/')) {
            return $this->fallbackImageResponse();
        }
        if (request()->has('size')) {
            $size = (int) request()->query('size');
            abort_unless(in_array($size, [80, 128, 192, 256, 320, 384, 512, 640, 768, 960], true), 422);
            $originalPath = $media->getPath();
            if (!$originalPath || !is_file($originalPath)) {
                return $this->fallbackImageResponse();
            }

            return $this->cachedFileResponse($this->generatedThumbPath($media, $originalPath, $size) ?: $originalPath, $noStore);
        }
        // путь к thumb
        $thumbPath = $media->getPath('thumb');

        // ✅ fallback: если thumb не существует — отдаём оригинал
        if (!$thumbPath || !file_exists($thumbPath)) {
            $originalPath = $media->getPath();

            if (!$originalPath || !file_exists($originalPath)) {
                return $this->fallbackImageResponse();
            }

            $generatedThumbPath = $this->generatedThumbPath($media, $originalPath);

            return $this->cachedFileResponse($generatedThumbPath ?: $originalPath, $noStore);
        }

        return $this->cachedFileResponse($thumbPath, $noStore);
    }

    public function showBig($mediaId, $modelId, $mediaName)
    {
        $media = Media::findOrFail($mediaId);

        abort_if(EcDocumentLibrary::isEc($media), 404);
        $path = $media->getPath();

        if (!$path || !file_exists($path)) {
            return $this->fallbackImageResponse();
        }

        return $this->cachedFileResponse($path, $media->model_type === (new Workorder())->getMorphClass());
    }

    private function fallbackImageResponse()
    {
        return $this->cachedFileResponse(public_path('img/noimage.png'));
    }

    private function cachedFileResponse(string $path, bool $noStore = false)
    {
        $response = response()->file($path);
        if ($noStore) {
            $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
            $response->headers->remove('Last-Modified');
            $response->headers->remove('ETag');

            return $response;
        }
        $mtime = file_exists($path) ? (int) filemtime($path) : time();

        $response->setPublic();
        $response->setMaxAge(604800);
        $response->setSharedMaxAge(604800);
        $response->setEtag(md5($path . '|' . $mtime . '|' . (string) @filesize($path)));
        $response->setLastModified((new \DateTimeImmutable())->setTimestamp($mtime));
        $response->isNotModified(request());

        return $response;
    }

    private function generatedThumbPath(Media $media, string $originalPath, ?int $previewSize = null): ?string
    {
        return app(\App\Services\Media\GalleryThumbnailService::class)->generate($media, $originalPath, $previewSize);
    }

    public function get_photos(Workorder $workorder, Request $request)
    {
        $category = $request->query('category', 'photos'); // по умолчанию photos


        $uploadedPhotos = [];

        foreach ($workorder->getMedia($category) as $media) {
            if (EcDocumentLibrary::isEc($media)) continue;
            $uploadedPhotos[] = [
                'id' => $media->id,
                'big_url' => route('image.show.big', [
                    'mediaId' => $media->id,
                    'modelId' => $workorder->id,
                    'mediaName' => $category,
                ]),
                'thumb_url' => route('image.show.thumb', [
                    'mediaId' => $media->id,
                    'modelId' => $workorder->id,
                    'mediaName' => $category,
                ]),
                'alt' => $media->name ?? 'Photo',
            ];
        }

        return response()->json([
            'success' => true,
            'photos' => $uploadedPhotos,
            'photo_count' => count($uploadedPhotos),
        ]);
    }

    public function store_pdf_workorders(Request $request, $id)
    {
        $workorder = Workorder::findOrFail($id);
        $isVideo = $request->input('doc_kind') === 'video';

        $request->validate([
            'pdf' => $isVideo
                ? 'required|file|mimetypes:video/mp4,video/quicktime,video/webm|max:51200'
                : 'required|file|mimes:pdf,jpg,jpeg,png,webp|max:51200',
            'document_name' => 'nullable|string|max:255',
            'doc_kind' => ['nullable', $isVideo ? \Illuminate\Validation\Rule::in(['video']) : \Illuminate\Validation\Rule::exists('document_categories', 'key')->whereNull('deleted_at')],
        ]);

        $duplicate = DB::transaction(function () use ($request, $workorder) {
            $pdf = $request->file('pdf');
            $documentName = $request->input('document_name');
            $docKind = $request->input('doc_kind') ?: 'general';
            $properties = ['doc_kind' => $docKind, 'original_name' => $pdf->getClientOriginalName()];
            if ($pdf->getMimeType() === 'application/pdf') {
                Workorder::whereKey($workorder->id)->lockForUpdate()->firstOrFail();
                $library = app(EcDocumentLibrary::class);
                $properties['sha256'] = $library->fingerprint($pdf->getPathname());
                if ($library->hasVisiblePdf($workorder, $pdf, $properties['sha256'])) return true;
            }
            if ($documentName) $properties['document_name'] = $documentName;

            // Формируем уникальное читаемое имя файла
            $filename = 'wo_' . $workorder->number . '_' . now()->format('Ymd_Hi') . '_' . Str::random(3) . '.' . $pdf->extension();

            $workorder->addMedia($pdf)
                ->usingName($documentName ?: pathinfo($pdf->getClientOriginalName(), PATHINFO_FILENAME))
                ->withCustomProperties($properties)
                ->usingFileName($filename)
                ->toMediaCollection('pdfs');
            return false;
        });

        // Формируем список загруженных PDF для фронта
        $uploadedPdfs = [];
        foreach (app(EcDocumentLibrary::class)->pdfs($workorder) as $media) {
            if (!$media->id) continue;
            // process-document generations are accessed from the process row, not the library
            if ($media->getCustomProperty('source') === 'process_document') continue;

            $uploadedPdfs[] = [
                'id' => $media->id,
                'read_only' => $media->getCustomProperty('source') === \App\Models\EcRegisterEntry::DOCUMENT_SOURCE,
                'name' => EcDocumentLibrary::woName($media),
                'file_name' => EcDocumentLibrary::woFilename($media),
                'size' => $media->size,
                'created_at' => $media->created_at->format('Y-m-d H:i:s'),
                'url' => route('workorders.pdf.show', [
                    'workorderId' => $workorder->id,
                    'mediaId' => $media->id,
                ]),
                'download_url' => route('workorders.pdf.download', [
                    'workorderId' => $workorder->id,
                    'mediaId' => $media->id,
                ]),
            ];
        }

        return response()->json([
            'success' => true,
            'pdfs' => $uploadedPdfs,
            'duplicate' => $duplicate,
            'pdf_count' => app(EcDocumentLibrary::class)->rows($workorder)->count(),
        ]);
    }

    public function showPdf($workorderId, $mediaId)
    {
        $workorder = Workorder::findOrFail($workorderId);
        $media = $workorder->getMedia('pdfs')->where('id', $mediaId)->first();

        if (!$media) {
            abort(404, 'PDF not found');
        }

        $library = app(EcDocumentLibrary::class);
        abort_unless($library->canRead($media), 404);
        $filePath = $library->filePath($media);

        if (!file_exists($filePath)) {
            abort(404, 'PDF file not found');
        }

        return response()->file($filePath, [
            'Content-Type' => $media->mime_type,
            'Content-Disposition' => 'inline; filename="' . EcDocumentLibrary::woFilename($media) . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function downloadPdf($workorderId, $mediaId)
    {
        $workorder = Workorder::findOrFail($workorderId);
        $media = $workorder->getMedia('pdfs')->where('id', $mediaId)->first();

        if (!$media) {
            abort(404, 'PDF not found');
        }

        $library = app(EcDocumentLibrary::class);
        abort_unless($library->canRead($media), 404);
        $filePath = $library->filePath($media);

        if (!file_exists($filePath)) {
            abort(404, 'PDF file not found');
        }

        return response()->download($filePath, EcDocumentLibrary::woFilename($media), ['Cache-Control' => 'private, no-store']);
    }

    public function showWorkorderScan(Request $request, Workorder $workorder, int $mediaId): BinaryFileResponse
    {
        abort_if($workorder->is_draft, 404);
        $scan = $workorder->scanDocuments()->findOrFail($mediaId);
        $path = $scan->getPath();
        abort_unless(is_file($path) && is_readable($path), 404);

        $disposition = $request->boolean('download')
            ? ResponseHeaderBag::DISPOSITION_ATTACHMENT
            : ResponseHeaderBag::DISPOSITION_INLINE;

        return response()->file($path, [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate()->setContentDisposition(
            $disposition,
            $scan->getCustomProperty('original_name', $scan->file_name),
            'scan.pdf',
        );
    }

    public function delete_pdf($id)
    {
        $media = Media::findOrFail($id);
        abort_if($media->getCustomProperty('source') === \App\Models\EcRegisterEntry::DOCUMENT_SOURCE, 403);

        // Проверяем, что это PDF из коллекции pdfs
        if ($media->collection_name !== 'pdfs') {
            return response()->json(['error' => 'Invalid file type'], 400);
        }

        $media->delete();

        return response()->json(['success' => true]);
    }

    /** Update library display metadata without changing the file or generated-document source. */
    public function rename_pdf(Request $request, $id)
    {
        $media = Media::findOrFail($id);
        abort_if($media->getCustomProperty('source') === \App\Models\EcRegisterEntry::DOCUMENT_SOURCE, 403);
        if ($media->collection_name !== 'pdfs') {
            return response()->json(['error' => 'Invalid file type'], 400);
        }
        $sourceKinds = ['process_document' => 'ec_draft', 'fc_document' => 'fc', 'machining_final' => 'machining'];
        $sourceKind = $sourceKinds[$media->getCustomProperty('source')] ?? null;
        $currentKind = $media->getCustomProperty('doc_kind') ?: ($sourceKind ?? 'general');
        $isVideo = str_starts_with((string) $media->mime_type, 'video/');
        $allowedKinds = $isVideo ? ['video'] : \App\Models\DocumentCategory::query()
            ->where('key', '<>', 'video')->pluck('key')->all();
        // An existing removed category may be retained, but cannot be newly assigned.
        $allowedKinds[] = $currentKind;
        if ($sourceKind) $allowedKinds[] = $sourceKind;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'doc_kind' => ['sometimes', 'required', 'string', \Illuminate\Validation\Rule::in($allowedKinds)],
        ]);

        $media->setCustomProperty('document_name', trim($data['name']));
        if (array_key_exists('doc_kind', $data)) $media->setCustomProperty('doc_kind', $data['doc_kind']);
        $media->save();

        return response()->json(['success' => true, 'name' => trim($data['name'])]);
    }

    public function move_workorder_media(Request $request, Media $media)
    {
        abort_if(EcDocumentLibrary::inUse($media), 409);
        abort_if($media->getCustomProperty('source') === \App\Models\EcRegisterEntry::DOCUMENT_SOURCE, 403);
        $data = $request->validate([
            'workorder_id' => ['required','integer'],
            'to'           => ['required','string','max:50'],
        ]);

        $workorder = Workorder::findOrFail($data['workorder_id']);

        // защита: медиа должно принадлежать этому воркордеру
        if ((int)$media->model_id !== (int)$workorder->id || $media->model_type !== $workorder->getMorphClass()) {
            return response()->json(['message' => 'Media does not belong to this workorder'], 422);
        }

        $toCollection = $data['to'];

        $this->photoStorage->move($workorder, $media, $toCollection);

        return response()->json(['success' => true]);
    }

    public function upload_workorder_media(Request $request, Workorder $workorder)
    {
        $data = $request->validate([
            'group'        => ['required','string','max:50'],
            'files'        => ['required'],
            'files.*'      => ['file','mimes:jpg,jpeg,png,webp','max:15360'], // 15MB
        ]);

        $group = $data['group'];

        // multiple upload
        foreach ($request->file('files', []) as $file) {
            $this->photoStorage->store($workorder, $file, $group);
        }

        return response()->json(['success' => true]);
    }
}
