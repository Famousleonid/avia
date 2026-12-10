<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureScanImportToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('scan_imports.token');
        $actual = $request->bearerToken();

        if ($expected === '' || $actual === null || ! hash_equals($expected, $actual)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        return $next($request);
    }
}
