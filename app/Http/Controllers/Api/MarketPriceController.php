<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MarketPrice;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class MarketPriceController extends Controller
{
    public function sync()
    {
        $exitCode = Artisan::call('market-prices:sync');
        $output = trim(Artisan::output());

        if ($exitCode !== 0) {
            return response()->json([
                'success' => false,
                'message' => $output ?: 'External market-price sync failed.',
            ], 503);
        }

        return response()->json([
            'success' => true,
            'message' => $output ?: 'Market prices synchronized.',
        ]);
    }

    public function index()
    {
        $latestDates = DB::table('market_prices')
            ->select('market_key', 'crop')
            ->selectRaw('MAX(price_date) as latest_date')
            ->groupBy('market_key', 'crop');

        $prices = MarketPrice::query()
            ->joinSub($latestDates, 'latest_prices', function ($join) {
                $join->on('latest_prices.market_key', '=', 'market_prices.market_key')
                    ->on('latest_prices.crop', '=', 'market_prices.crop')
                    ->on('latest_prices.latest_date', '=', 'market_prices.price_date');
            })
            ->select('market_prices.*')
            ->selectSub(function (Builder $query) {
                $query->from('market_prices as previous_prices')
                    ->select('price_per_kg')
                    ->whereColumn('previous_prices.market_key', 'market_prices.market_key')
                    ->whereColumn('previous_prices.crop', 'market_prices.crop')
                    ->whereColumn('previous_prices.price_date', '<', 'market_prices.price_date')
                    ->orderByDesc('previous_prices.price_date')
                    ->limit(1);
            }, 'previous_price_per_kg')
            ->orderBy('market_prices.region')
            ->orderBy('market_prices.market')
            ->orderBy('market_prices.crop')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $prices,
            'meta' => [
                'source' => 'database',
                'updated_at' => $prices->max('updated_at'),
                'count' => $prices->count(),
            ],
        ]);
    }
}
