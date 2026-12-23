<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class CollectorMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user || $user->role !== 'collector' || ! $user->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Huna ruhusa ya kufungua kituo cha ukusanyaji.',
            ], 403);
        }

        return $next($request);
    }
}
