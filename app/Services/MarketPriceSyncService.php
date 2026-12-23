<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class MarketPriceSyncService
{
    private const SOURCE = 'HDX / WFP Tanzania Live';

    public function sync(): array
    {
        set_time_limit(120);

        $url = config('services.market_prices.hdx_url');
        if (!$url) {
            throw new RuntimeException('The HDX Tanzania market-price CSV URL is not configured.');
        }

        $rows = $this->fetchHdxRecords($url);
        if (!$rows) {
            throw new RuntimeException('The HDX Tanzania CSV contained no supported price records.');
        }

        $now = now()->toIso8601String();
        DB::transaction(function () use ($rows, $now): void {
            foreach ($rows as &$row) {
                $row['wholesale_price'] = $row['price_per_kg'];
                $row['recorded_at'] = $row['price_date'];
                $row['source_name'] = $row['source'];
                $row['weekly_change_percent'] = null;
                $row['created_at'] = $now;
                $row['updated_at'] = $now;
            }
            unset($row);

            foreach (array_chunk($rows, 500) as $batch) {
                DB::table('market_prices')->upsert(
                    $batch,
                    ['market_key', 'crop', 'price_date'],
                    [
                        'region',
                        'market',
                        'district',
                        'latitude',
                        'longitude',
                        'price_per_kg',
                        'wholesale_price',
                        'currency',
                        'supply_status',
                        'source',
                        'recorded_at',
                        'source_name',
                        'weekly_change_percent',
                        'updated_at',
                    ]
                );
            }
        });

        return [
            'source' => self::SOURCE,
            'synced_count' => count($rows),
        ];
    }

    private function fetchHdxRecords(string $url): array
    {
        $path = tempnam(sys_get_temp_dir(), 'hdx-market-prices-');
        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary file for the HDX market-price CSV.');
        }

        try {
            $response = Http::connectTimeout(15)
                ->timeout(60)
                ->withOptions(['sink' => $path])
                ->get($url);
            $response->throw();

            $stream = fopen($path, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Unable to open the downloaded HDX market-price CSV.');
            }

            try {
                return $this->parseHdxCsv($stream);
            } finally {
                fclose($stream);
            }
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function parseHdxCsv($stream): array
    {
        $headers = fgetcsv($stream, null, ',', '"', '');
        if (!$headers) {
            throw new RuntimeException('The HDX Tanzania market-price CSV is empty.');
        }

        $headerIndexes = [];
        foreach ($headers as $index => $header) {
            $normalized = Str::of((string) $header)
                ->trim()
                ->lower()
                ->ascii()
                ->replaceMatches('/[^a-z0-9]+/', '')
                ->toString();
            $headerIndexes[$normalized] = $index;
        }

        $requiredHeaders = [
            'date',
            'admin1',
            'admin2',
            'market',
            'latitude',
            'longitude',
            'commodity',
            'unit',
            'currency',
            'price',
        ];
        foreach ($requiredHeaders as $header) {
            if (!array_key_exists($header, $headerIndexes)) {
                throw new RuntimeException("The HDX Tanzania CSV is missing the required {$header} column.");
            }
        }

        $latestByMarketCommodity = [];
        while (($values = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $record = [];
            foreach ($requiredHeaders as $header) {
                $record[$header] = trim((string) ($values[$headerIndexes[$header]] ?? ''));
            }

            $row = $this->normalizeHdxRecord($record);
            if (!$row) {
                continue;
            }

            $key = implode('|', [
                Str::lower($row['region']),
                Str::lower($row['market']),
                $row['crop'],
            ]);
            $current = $latestByMarketCommodity[$key] ?? null;
            if (!$current || $row['price_date'] >= $current['price_date']) {
                $latestByMarketCommodity[$key] = $row;
            }
        }

        return array_values($latestByMarketCommodity);
    }

    private function normalizeHdxRecord(array $record): ?array
    {
        $region = $record['admin1'];
        $market = $record['market'];
        $commodity = $record['commodity'];
        $crop = Str::limit(Str::slug($commodity), 60, '');
        $latitude = is_numeric($record['latitude']) ? (float) $record['latitude'] : null;
        $longitude = is_numeric($record['longitude']) ? (float) $record['longitude'] : null;
        $currency = strtoupper($record['currency']);
        $price = $this->pricePerKg($record['price'], $record['unit']);

        if (
            !$region
            || !$market
            || !$crop
            || !$price
            || !in_array($currency, ['TZS', 'TSH'], true)
            || $latitude === null
            || $longitude === null
            || $latitude < -90
            || $latitude > 90
            || $longitude < -180
            || $longitude > 180
            || !$record['date']
        ) {
            return null;
        }

        try {
            $priceDate = Carbon::parse($record['date'])->toDateString();
        } catch (Throwable) {
            return null;
        }

        return [
            'market_key' => Str::limit(Str::slug($region.'-'.$market), 160, ''),
            'region' => Str::limit($region, 120, ''),
            'market' => Str::limit($market, 180, ''),
            'district' => $record['admin2'] ? Str::limit($record['admin2'], 120, '') : null,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'crop' => $crop,
            'price_per_kg' => $price,
            'currency' => 'TZS',
            'supply_status' => 'N/A',
            'price_date' => $priceDate,
            'source' => self::SOURCE,
        ];
    }

    private function pricePerKg(string $price, string $unit): ?float
    {
        $normalizedPrice = str_replace([',', 'TZS', 'TSH', ' '], '', strtoupper($price));
        if (!is_numeric($normalizedPrice) || (float) $normalizedPrice <= 0) {
            return null;
        }

        $normalizedUnit = Str::lower(trim($unit));
        if (preg_match('/^(?:(\d+(?:\.\d+)?)\s*)?(?:kg|kilograms?)$/', $normalizedUnit, $matches)) {
            $quantityKg = isset($matches[1]) && $matches[1] !== '' ? (float) $matches[1] : 1;
        } elseif (preg_match('/^(\d+(?:\.\d+)?)\s*(?:g|grams?)$/', $normalizedUnit, $matches)) {
            $quantityKg = (float) $matches[1] / 1000;
        } else {
            return null;
        }

        if ($quantityKg <= 0) {
            return null;
        }

        return round((float) $normalizedPrice / $quantityKg, 2);
    }
}
