<?php

use App\Http\Controllers\AIController;
use App\Http\Controllers\Api\Admin\AnnouncementController;
//use App\Http\Controllers\Api\Admin\CropController; as AdminCropController;
use App\Http\Controllers\Api\Admin\DashboardController;
//use App\Http\Controllers\Api\Admin\FarmController; // as AdminFarmController;
use App\Http\Controllers\Api\Admin\FarmingTipController;
use App\Http\Controllers\Api\Admin\UserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CropActivityController;
use App\Http\Controllers\Api\CropController;
use App\Http\Controllers\Api\FarmController;
use App\Http\Controllers\Api\HarvestMarketplaceController;
use App\Http\Controllers\Api\KijiweController;
use App\Http\Controllers\Api\MarketPriceController;
use App\Http\Controllers\Api\MarketPriceSyncController;
use App\Http\Controllers\Api\SoilAnalysisController;
use App\Http\Controllers\Api\WeatherController;
use App\Services\GeminiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;




/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// public routes which no need for a token
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::get('/market-prices', [MarketPriceController::class, 'index']);
Route::post('/market-prices/sync', [MarketPriceSyncController::class, 'sync'])
    ->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
Route::get('/kijiwe/posts', [KijiweController::class, 'index']);

// protected routes with tokens
Route::middleware('auth:sanctum')->group(function() {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/kijiwe/premium/posts', [KijiweController::class, 'premiumIndex']);
    Route::post('/kijiwe/posts', [KijiweController::class, 'storePost']);
    Route::post('/kijiwe/posts/{postId}/replies', [KijiweController::class, 'storeReply']);
    Route::post('/kijiwe/posts/{postId}/like', [KijiweController::class, 'toggleLike']);
    Route::post('/kijiwe/consultations', [KijiweController::class, 'bookConsultation']);
    Route::post('/ai/analyze-soil', [SoilAnalysisController::class, 'analyze']);

    Route::post('/harvest-listings', [HarvestMarketplaceController::class, 'storeListing']);
    Route::get('/harvest-listings/mine', [HarvestMarketplaceController::class, 'myListings']);
    Route::delete('/harvest-listings/{listing}', [HarvestMarketplaceController::class, 'destroyListing']);
    Route::post('/harvest-orders', [HarvestMarketplaceController::class, 'storeOrder']);
    Route::get('/harvest-orders/incoming', [HarvestMarketplaceController::class, 'incomingOrders']);
    Route::get('/harvest-orders/mine', [HarvestMarketplaceController::class, 'outgoingOrders']);
    Route::patch('/harvest-orders/{order}/decision', [HarvestMarketplaceController::class, 'decideOrder']);

    // farms crud
    Route::apiResource('farms', FarmController::class);

    // crop nested under farms
    Route::apiResource('farms.crops', CropController::class);

    // activities nested under crops
    Route::apiResource('crops.activities', CropActivityController::class)
          ->only(['index', 'store', 'destroy']);

    // weather routes
    Route::get('farms/{farm}/weather', [WeatherController::class, 'current']);
    Route::get('farms/{farm}/weather/forecast', [WeatherController::class, 'forecast']);

    // Admin routes - protected by auth and admin middleware
    Route::prefix('admin')->middleware('admin')->group(function () {
        Route::get('/dashboard/stats', [DashboardController::class, 'stats']);

        // users management
        Route::apiResource('users', UserController::class)->only(['index','store','show','update','destroy']);

        // farmers / farms management
        Route::apiResource('farms', FarmController::class);

        // crops
        Route::apiResource('crops', CropController::class);

        // farming tips
        Route::apiResource('tips', FarmingTipController::class);

        // announcements
        Route::apiResource('announcements', AnnouncementController::class);
    });
});

// routes protected with token to read notifications
Route::middleware('auth:sanctum')->get('/notifications', function (Request $request) {
    return response()->json($request->user()->unreadNotifications()->latest()->get());
});

Route::middleware('auth:sanctum')->patch('/notifications/{notification}/read', function (Request $request, string $notification) {
    $userNotification = $request->user()->unreadNotifications()->where('id', $notification)->firstOrFail();
    $userNotification->markAsRead();

    return response()->json(['success' => true]);
});

// routes for gemini api ask function
Route::post('/ask-ai', [AIController::class, 'ask']);

// test AI
// Route::get('/test-ai', function (GeminiService $gemini) {
//     $reply = $gemini->generate(
//         "Jibu kwa sentensi moja tu. Raisi wa sasa wa nchi ya Tanzania anaitwa nani?"
//     );

//     return response()->json([
//         'reply' => $reply
//     ]);
// });

