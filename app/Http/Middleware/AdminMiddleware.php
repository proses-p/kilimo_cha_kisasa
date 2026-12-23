<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class AdminMiddleware
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        $isAdmin = $user
            && $user->role === 'admin'
            && $user->is_active;

        if (!$isAdmin) {
            return response()->json([
                'success' => false,
                'message' => 'Huna ruhusa ya kufungua eneo la usimamizi.'
            ], 403);
        }

        return $next($request);
    }
}
