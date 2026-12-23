<?php

use App\Http\Controllers\AIController;
use App\Http\Controllers\Api\Admin\AnnouncementController;
use App\Http\Controllers\Api\Admin\AdminControlCenterController;
//use App\Http\Controllers\Api\Admin\CropController; as AdminCropController;
use App\Http\Controllers\Api\Admin\DashboardController;
//use App\Http\Controllers\Api\Admin\FarmController; // as AdminFarmController;
use App\Http\Controllers\Api\Admin\FarmingTipController;
use App\Http\Controllers\Api\Admin\UserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CropActivityController;
use App\Http\Controllers\Api\CropController;
use App\Http\Controllers\Api\CooperativeController;
use App\Http\Controllers\Api\CooperativeMarketplaceController;
use App\Http\Controllers\Api\CollectorWorkspaceController;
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
Route::get('/market-prices/history', [MarketPriceController::class, 'history']);
Route::post('/market-prices/sync', [MarketPriceSyncController::class, 'sync'])
    ->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
Route::get('/kijiwe/posts', [KijiweController::class, 'index']);
Route::get('/kijiwe/communities', [KijiweController::class, 'communities']);
Route::get('/kijiwe/communities/{communityId}/posts', [KijiweController::class, 'communityPosts'])->whereNumber('communityId');
Route::get('/kijiwe/experts', [KijiweController::class, 'experts']);
Route::get('/cooperatives', [CooperativeController::class, 'index']);
Route::get('/cooperatives/{cooperative}', [CooperativeController::class, 'show']);
Route::get('/cooperative-market/stats', [CooperativeMarketplaceController::class, 'publicStats']);
Route::get('/public/hero-weather', [WeatherController::class, 'publicHero']);
Route::get('/cooperative-market/listings', [CooperativeMarketplaceController::class, 'listings']);
Route::post('/public/market-advisor', [CooperativeMarketplaceController::class, 'marketAssistant']);

// protected routes with tokens
Route::middleware('auth:sanctum')->group(function() {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/kijiwe/communities/{communityId}/join', [KijiweController::class, 'joinCommunity'])->whereNumber('communityId');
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

    Route::get('/cooperatives/mine/list', [CooperativeController::class, 'mine']);
    Route::post('/cooperatives/{cooperative}/membership', [CooperativeController::class, 'requestMembership']);
    Route::patch('/cooperatives/{cooperative}/memberships/{membership}/decision', [CooperativeController::class, 'membershipDecision']);
    Route::patch('/cooperative-memberships/{membership}/leave', [CooperativeController::class, 'leaveMembership']);
    Route::get('/cooperatives/{cooperative}/members', [CooperativeController::class, 'members']);
    Route::post('/cooperatives/{cooperative}/officials', [CooperativeController::class, 'appointOfficial']);
    Route::post('/cooperatives/{cooperative}/rules', [CooperativeController::class, 'storeRule']);
    Route::post('/cooperatives/{cooperative}/documents', [CooperativeController::class, 'storeDocument']);
    Route::get('/cooperative-documents/{document}/download', [CooperativeController::class, 'downloadDocument']);

    Route::get('/buyer/profile', [CooperativeMarketplaceController::class, 'buyerProfile']);
    Route::post('/buyer/profile', [CooperativeMarketplaceController::class, 'registerBuyer']);
    Route::post('/buyer/documents', [CooperativeMarketplaceController::class, 'buyerDocument']);
    Route::post('/cooperatives/{cooperative}/contributions', [CooperativeMarketplaceController::class, 'contribute']);
    Route::post('/cooperatives/{cooperative}/soko/workspace/bags', [CooperativeMarketplaceController::class, 'submitBagContribution']);
    Route::get('/cooperatives/{cooperative}/soko/workspace', [CooperativeMarketplaceController::class, 'workspace']);
    Route::get('/cooperatives/{cooperative}/contributions', [CooperativeMarketplaceController::class, 'contributions']);
    Route::patch('/harvest-contributions/{contribution}/verification', [CooperativeMarketplaceController::class, 'verifyContribution']);
    Route::get('/cooperatives/{cooperative}/inventory', [CooperativeMarketplaceController::class, 'inventory']);
    Route::post('/cooperatives/{cooperative}/marketplace-listings', [CooperativeMarketplaceController::class, 'createListing']);
    Route::post('/cooperative-market/purchase-requests', [CooperativeMarketplaceController::class, 'createPurchaseRequest']);
    Route::get('/cooperative-market/purchase-requests/mine', [CooperativeMarketplaceController::class, 'purchaseRequests']);
    Route::get('/cooperatives/{cooperative}/purchase-requests', [CooperativeMarketplaceController::class, 'cooperativeRequests']);
    Route::patch('/purchase-requests/{purchase}/negotiate', [CooperativeMarketplaceController::class, 'negotiatePurchase']);
    Route::post('/purchase-requests/{purchase}/confirm', [CooperativeMarketplaceController::class, 'confirmPurchase']);
    Route::patch('/marketplace-transactions/{transaction}/status', [CooperativeMarketplaceController::class, 'transactionStatus']);
    Route::post('/marketplace-transactions/{transaction}/logistics', [CooperativeMarketplaceController::class, 'createLogistics']);
    Route::post('/logistics/{assignmentId}/confirm-delivery', [CooperativeMarketplaceController::class, 'confirmDelivery']);
    Route::post('/marketplace-transactions/{transaction}/payments', [CooperativeMarketplaceController::class, 'recordPayment']);
    Route::post('/marketplace-transactions/{transaction}/payouts/calculate', [CooperativeMarketplaceController::class, 'calculatePayouts']);
    Route::post('/cooperative-market/assistant', [CooperativeMarketplaceController::class, 'marketAssistant']);
    Route::get('/cooperative-market/transactions/mine', [CooperativeMarketplaceController::class, 'buyerTransactions']);
    Route::get('/cooperatives/{cooperative}/transactions', [CooperativeMarketplaceController::class, 'cooperativeTransactions']);
    Route::get('/marketplace-transactions/{transaction}', [CooperativeMarketplaceController::class, 'transactionDetails']);

    Route::prefix('collector')->middleware('collector')->group(function () {
        Route::get('/workspace', [CollectorWorkspaceController::class, 'workspace']);
        Route::patch('/contributions/{contribution}/intake', [CollectorWorkspaceController::class, 'verifyIntake']);
        Route::post('/direct-intakes', [CollectorWorkspaceController::class, 'storeDirectIntake']);
        Route::post('/settlements', [CollectorWorkspaceController::class, 'settle']);
        Route::post('/batches/{batch}/disburse', [CollectorWorkspaceController::class, 'markDisbursed']);
    });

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
        Route::get('/control-center/overview', [AdminControlCenterController::class, 'overview']);
        Route::get('/control-center/users', [AdminControlCenterController::class, 'users']);
        Route::get('/control-center/verified-cooperatives', [AdminControlCenterController::class, 'verifiedCooperatives']);
        Route::patch('/control-center/users/{user}/role', [AdminControlCenterController::class, 'assignRole']);
        Route::patch('/control-center/users/{user}/status', [AdminControlCenterController::class, 'setUserStatus']);
        Route::get('/control-center/communities', [AdminControlCenterController::class, 'communities']);
        Route::post('/control-center/communities', [AdminControlCenterController::class, 'storeCommunity']);
        Route::match(['put', 'patch'], '/control-center/communities/{communityId}', [AdminControlCenterController::class, 'updateCommunity'])->whereNumber('communityId');
        Route::delete('/control-center/communities/{communityId}', [AdminControlCenterController::class, 'deleteCommunity'])->whereNumber('communityId');
        Route::get('/control-center/moderation', [AdminControlCenterController::class, 'moderation']);
        Route::delete('/control-center/discussions/{postId}', [AdminControlCenterController::class, 'deleteDiscussion'])->whereNumber('postId');
        Route::delete('/control-center/comments/{replyId}', [AdminControlCenterController::class, 'deleteComment'])->whereNumber('replyId');
        Route::get('/control-center/experts', [AdminControlCenterController::class, 'experts']);
        Route::post('/control-center/experts', [AdminControlCenterController::class, 'saveExpert']);
        Route::put('/control-center/experts/{userId}', [AdminControlCenterController::class, 'saveExpert'])->whereNumber('userId');
        Route::delete('/control-center/experts/{user}', [AdminControlCenterController::class, 'removeExpert']);
        Route::get('/control-center/prices', [AdminControlCenterController::class, 'prices']);
        Route::post('/control-center/prices', [AdminControlCenterController::class, 'saveManualPrice']);
        Route::put('/control-center/prices/{marketPrice}', [AdminControlCenterController::class, 'saveManualPrice']);
        Route::get('/control-center/transport-rates', [AdminControlCenterController::class, 'transportRates']);
        Route::post('/control-center/transport-rates', [AdminControlCenterController::class, 'storeTransportRate']);
        Route::put('/control-center/transport-rates/{rateId}', [AdminControlCenterController::class, 'updateTransportRate'])->whereNumber('rateId');
        Route::delete('/control-center/transport-rates/{rateId}', [AdminControlCenterController::class, 'deleteTransportRate'])->whereNumber('rateId');
        Route::post('/control-center/sync-kcp', [AdminControlCenterController::class, 'syncKcpPrices']);
        Route::post('/control-center/sync-tfc', [AdminControlCenterController::class, 'syncTfcCooperatives']);

        Route::get('/dashboard/stats', [DashboardController::class, 'stats']);
        Route::get('/cooperatives', [CooperativeController::class, 'adminIndex']);
        Route::post('/cooperatives', [CooperativeController::class, 'store']);
        Route::match(['post', 'put', 'patch'], '/cooperatives/{cooperative}', [CooperativeController::class, 'update']);
        Route::delete('/cooperatives/{cooperative}', [CooperativeController::class, 'destroy']);
        Route::patch('/cooperatives/{cooperative}/verification', [CooperativeController::class, 'verificationDecision']);
        Route::get('/buyers', [CooperativeMarketplaceController::class, 'adminBuyers']);
        Route::patch('/buyers/{profile}/verification', [CooperativeMarketplaceController::class, 'verifyBuyer']);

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

