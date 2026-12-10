<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MarketPriceSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

class MarketPriceSyncController extends Controller
{
    public function sync(MarketPriceSyncService $syncService): JsonResponse
    {
        try {
            $result = $syncService->sync();

            return response()->json([
                'success' => true,
                'source' => $result['source'],
                'synced_count' => $result['synced_count'],
                'updated_at' => now()->toIso8601String(),
            ]);
        } catch (Throwable $exception) {
            Log::error('Market price sync request failed.', [
                'message' => $exception->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Market-price sync failed: '.$exception->getMessage(),
            ], 503);
        }
    }
}
