<?php

namespace App\Http\Controllers\Admin;

use App\Services\EcOemCorrection;
use Illuminate\Http\{JsonResponse, Request};

final class EcOemCorrectionController
{
    public function __invoke(Request $request, int $entry, EcOemCorrection $correction): JsonResponse
    {
        abort_unless(EcOemCorrection::permitted($request->user()), 403);
        $confirm = $request->input('stage') === 'confirm';
        $data = $request->validate([
            'stage' => 'required|in:review,confirm',
            'revision_id' => 'nullable|integer|min:1',
            'entry_version' => 'required|integer|min:0',
            'version' => 'required|integer|min:0',
            'result' => 'required|in:withdraw,customer',
            'reason' => 'required|string|min:5|max:1000',
            'media_id' => 'required|integer|min:1',
            'token' => $confirm ? 'required|string|size:64' : 'prohibited',
            'confirmed' => $confirm ? 'required|accepted' : 'prohibited',
        ]);
        $result = $correction->process($entry, $request->user(), $data);
        if ($confirm) $request->session()->flash('ec_notice', $result['message']);

        return response()->json($result)->header('Cache-Control', 'no-store');
    }
}
