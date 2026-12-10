<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class SyncMarketPrices extends Command
{
    protected $signature = 'market-prices:sync';

    protected $description = 'Fetch Tanzanian food prices from WFP and store normalized TZS/kg records.';

    public function handle(): int
    {
        $config = config('services.market_prices');
        $apiKey = $config['api_key'];
        $supabaseUrl = rtrim((string) config('services.supabase.url'), '/');
        $supabaseKey = config('services.supabase.service_role_key');
        if (!$apiKey || !$supabaseUrl || !$supabaseKey) {
            $this->error('Set WFP_MARKET_PRICES_API_KEY, SUPABASE_URL, and SUPABASE_SERVICE_ROLE_KEY before syncing.');
            return self::FAILURE;
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['APIKey' => $apiKey])
                ->timeout(30)
                ->get($config['feed_url'], ['country' => 'TZ']);
            $response->throw();

            $payload = $response->json();
            $records = $this->extractRecords($payload);
            $prices = collect($records)
                ->map(fn (array $record) => $this->normalizeRecord($record))
                ->filter()
                ->groupBy(fn (array $price) => implode('|', [
                    $price['market_key'],
                    $price['crop'],
                    $price['price_date'],
                ]))
                ->map(fn ($group) => $group->last())
                ->values();

            if ($prices->isEmpty()) {
                throw new RuntimeException('The configured feed returned no supported Tanzanian crop prices in TZS/kg.');
            }

            foreach ($prices->chunk(500) as $batch) {
                Http::acceptJson()
                    ->withHeaders([
                        'apikey' => $supabaseKey,
                        'Authorization' => 'Bearer '.$supabaseKey,
                        'Prefer' => 'resolution=merge-duplicates,return=minimal',
                    ])
                    ->timeout(30)
                    ->post($supabaseUrl.'/rest/v1/market_prices?on_conflict=market_key,crop,price_date', $batch->all())
                    ->throw();
            }

            $this->info("Synchronized {$prices->count()} market prices to Supabase.");
            return self::SUCCESS;
        } catch (\Throwable $exception) {
            report($exception);
            $this->error('Market-price sync failed: '.$exception->getMessage());
            return self::FAILURE;
        }
    }

    private function extractRecords(mixed $payload): array
    {
        if (!is_array($payload)) {
            throw new RuntimeException('The market-price feed did not return a JSON object or array.');
        }

        foreach (['data', 'results', 'items', 'prices', 'records'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                return array_values($payload[$key]);
            }
        }

        return array_is_list($payload) ? $payload : [];
    }

    private function normalizeRecord(array $record): ?array
    {
        $commodity = Str::lower((string) ($record['commodity'] ?? $record['product'] ?? $record['crop'] ?? ''));
        $crop = match (true) {
            Str::contains($commodity, ['maize', 'corn', 'mahindi']) => 'maize',
            Str::contains($commodity, ['rice', 'mpunga']) => 'rice',
            Str::contains($commodity, ['bean', 'maharage']) => 'beans',
            Str::contains($commodity, ['sunflower', 'alizeti']) => 'sunflower',
            default => null,
        };
        $market = trim((string) ($record['market'] ?? $record['market_name'] ?? ''));
        $region = trim((string) ($record['admin1'] ?? $record['region'] ?? ''));
        $district = trim((string) ($record['admin2'] ?? $record['district'] ?? ''));
        $price = $this->pricePerKg($record['price'] ?? $record['value'] ?? null, $record['unit'] ?? null);
        $currency = strtoupper((string) ($record['currency'] ?? 'TZS'));
        $date = $record['date'] ?? $record['price_date'] ?? $record['reference_date'] ?? null;

        if (!$crop || !$market || !$region || !$price || $currency !== 'TZS' || !$date) {
            return null;
        }

        try {
            $priceDate = Carbon::parse($date)->toDateString();
        } catch (\Throwable) {
            return null;
        }

        return [
            'market_key' => Str::limit(Str::slug($region.'-'.$market), 160, ''),
            'region' => $region,
            'market' => $market,
            'district' => $district ?: null,
            'crop' => $crop,
            'price_per_kg' => $price,
            'currency' => 'TZS',
            'supply_status' => 'Wastani',
            'price_date' => $priceDate,
            'source' => 'wfp',
            'updated_at' => now()->toIso8601String(),
        ];
    }

    private function pricePerKg(mixed $price, mixed $unit): ?float
    {
        if (!is_numeric($price) || (float) $price <= 0 || !is_string($unit)) {
            return null;
        }

        $normalizedUnit = Str::lower(trim($unit));
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:kg|kilograms?)/', $normalizedUnit, $matches)) {
            $quantityKg = (float) $matches[1];
        } elseif (preg_match('/^(kg|kilogram|kilograms)$/', $normalizedUnit)) {
            $quantityKg = 1;
        } else {
            return null;
        }

        return round((float) $price / $quantityKg, 2);
    }
}
