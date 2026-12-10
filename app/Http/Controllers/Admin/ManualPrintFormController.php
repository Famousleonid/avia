<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Workorder;
use App\Services\ManualPrintForms;

class ManualPrintFormController extends Controller
{
    public function show(Workorder $workorder, string $kind, ManualPrintForms $forms)
    {
        abort_unless(isset(ManualPrintForms::KINDS[$kind]), 404);
        $workorder->loadMissing('unit.manuals');
        $manual = $workorder->unit?->manuals;
        $path = $manual ? $forms->resolve($manual, $kind) : null;
        if ($path) {
            return response()->file($path, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$kind.'-manual-'.$manual->id.'.pdf"',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return response()->view('admin.tdrs.manual-print-form-empty', [
            'workorder' => $workorder, 'manual' => $manual, 'title' => ManualPrintForms::KINDS[$kind],
        ])->header('Cache-Control', 'private, no-store');
    }
}
