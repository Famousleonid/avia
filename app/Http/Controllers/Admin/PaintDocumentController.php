<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaintAircraft;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class PaintDocumentController extends Controller
{
    public function aircraft()
    {
        return response()->json(['items' => PaintAircraft::orderBy('name')->get(['id', 'name']),
            'documents_count' => PaintAircraft::documentCount()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function storeAircraft(Request $request)
    {
        $data = $this->validateName($request);
        $aircraft = DB::transaction(fn () => PaintAircraft::create($data));
        return response()->json($aircraft->only(['id', 'name']), 201);
    }

    public function updateAircraft(Request $request, PaintAircraft $aircraft)
    {
        $data = $this->validateName($request, $aircraft);
        DB::transaction(fn () => $aircraft->update($data));
        return response()->json($aircraft->only(['id', 'name']));
    }

    private function validateName(Request $request, ?PaintAircraft $aircraft = null): array
    {
        return $request->validate(['name' => ['required', 'string', 'max:120',
            'not_regex:/[\x00-\x1F\x7F]/u', Rule::unique('paint_aircraft', 'name')->ignore($aircraft?->id)]]);
    }

    public function index(PaintAircraft $aircraft)
    {
        return response()->json(['items' => $aircraft->media()->where('collection_name', 'paint_documents')
            ->latest('id')->get()->map(fn (Media $media) => $this->item($aircraft, $media)),
            'documents_count' => PaintAircraft::documentCount()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, PaintAircraft $aircraft)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:20480']]);
        $file = $request->file('file');
        $name = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $file->getClientOriginalName()), 0, 200);
        $media = $aircraft->addMedia($file)->usingName($name)
            ->usingFileName(Str::uuid().'.'.$file->guessExtension())
            ->withCustomProperties(['uploaded_by' => $request->user()->id])
            ->toMediaCollection('paint_documents', 'private');
        activity('paint_documents')->performedOn($aircraft)->causedBy($request->user())->event('uploaded')
            ->withProperties(['media_id' => $media->id, 'name' => $name])->log('Paint document uploaded');
        return response()->json($this->item($aircraft, $media), 201);
    }

    public function show(PaintAircraft $aircraft, Media $media)
    {
        $this->assertBelongsTo($aircraft, $media);
        abort_unless(is_file($media->getPath()), 404);
        return response()->file($media->getPath(), [
            'Content-Type' => $media->mime_type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Request $request, PaintAircraft $aircraft, Media $media)
    {
        $this->assertBelongsTo($aircraft, $media);
        activity('paint_documents')->performedOn($aircraft)->causedBy($request->user())->event('deleted')
            ->withProperties(['media_id' => $media->id, 'name' => $media->name])->log('Paint document deleted');
        $media->delete();
        return response()->json(['success' => true]);
    }

    private function assertBelongsTo(PaintAircraft $aircraft, Media $media): void
    {
        abort_unless($media->model_type === $aircraft->getMorphClass()
            && (int) $media->model_id === (int) $aircraft->id
            && $media->collection_name === 'paint_documents', 404);
    }

    private function item(PaintAircraft $aircraft, Media $media): array
    {
        return ['id' => $media->id, 'name' => $media->name, 'mime' => $media->mime_type,
            'size' => $media->size, 'date' => format_project_date($media->created_at),
            'url' => route('paint.documents.show', [$aircraft, $media]),
            'delete_url' => route('paint.documents.destroy', [$aircraft, $media])];
    }
}
