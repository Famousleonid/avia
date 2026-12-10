<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\QuantumKitIssues;
use Illuminate\Http\Request;

class QuantumKitIssueSyncController extends Controller
{
    public function store(Request $request, QuantumKitIssues $issues)
    {
        $token = (string) config('services.quantum_sync.token');
        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 401);
        $issues->import($request->all());

        return response()->json(['success' => true, 'workorders' => $request->input('wo_count')]);
    }
}
