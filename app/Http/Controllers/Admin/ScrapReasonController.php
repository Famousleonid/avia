<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProjectSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ScrapReasonController extends Controller
{
    private const KEY = 'tdr.scrap_reasons';
    private const DEFAULTS = [
        'revision' => 0,
        'options' => [
            'Beyond repair limits',
            'Crack detected',
            'Corrosion beyond limits',
            'Damage beyond limits',
            'Dimensions out of limits',
            'Failed NDT inspection',
            'No approved repair available',
            'Unrepairable damage',
        ],
    ];

    public function index(): JsonResponse
    {
        return response()->json(ProjectSetting::valueFor(self::KEY, self::DEFAULTS));
    }

    public function update(Request $request): JsonResponse
    {
        abort_unless($request->user()->canManageScrapReasons(), 403);

        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'options' => ['present', 'array', 'max:50'],
            'options.*' => ['required', 'string', 'max:250', 'distinct:ignore_case', 'not_regex:/[\r\n]/'],
        ], [
            'options.*.distinct' => 'Each reason must be unique.',
            'options.*.required' => 'Enter a reason or remove the empty row.',
        ]);

        return DB::transaction(function () use ($data): JsonResponse {
            DB::table('project_settings')->insertOrIgnore([
                'key' => self::KEY,
                'value' => json_encode(self::DEFAULTS, JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $setting = ProjectSetting::where('key', self::KEY)->lockForUpdate()->firstOrFail();
            $revision = $setting->value['revision'];
            if ((int) $data['revision'] !== $revision) {
                return response()->json([
                    'message' => 'Someone else updated the list. Reload the saved reasons before editing again.',
                    'current' => $setting->value,
                ], 409);
            }

            $setting->value = ['revision' => $revision + 1, 'options' => array_values($data['options'])];
            $setting->save();

            return response()->json($setting->value);
        });
    }
}
