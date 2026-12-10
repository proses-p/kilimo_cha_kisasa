<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\MarketPriceSyncService;

class SyncMarketPrices extends Command
{
    protected $signature = 'market-prices:sync';

    protected $description = 'Fetch Tanzanian food prices and upsert normalized records to Supabase.';

    public function handle(MarketPriceSyncService $syncService): int
    {
        try {
            $result = $syncService->sync();
            $this->info("Synchronized {$result['synced_count']} market prices to Supabase using {$result['source']}.");
            return self::SUCCESS;
        } catch (\Throwable $exception) {
            report($exception);
            $this->error('Market-price sync failed: '.$exception->getMessage());
            return self::FAILURE;
        }
    }
}
