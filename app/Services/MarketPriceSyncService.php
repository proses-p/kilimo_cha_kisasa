<?php

namespace App\Services;

use Carbon\Carbon;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class MarketPriceSyncService
{
    private const REGION_ALIASES = [
        'morogoro' => 'Morogoro',
        'ruvuma' => 'Ruvuma',
        'iringa' => 'Iringa',
        'dodoma' => 'Dodoma',
        'dar es salaam' => 'Dar es Salaam',
        'dar' => 'Dar es Salaam',
        'kagera' => 'Kagera',
        'mbeya' => 'Mbeya',
        'mwanza' => 'Mwanza',
    ];

    public function sync(): array
    {
        $config = config('services.market_prices');
        $apiKey = $config['api_key'] ?? null;
        $bulletinUrl = $config['bulletin_url'] ?? null;
        $sources = [];
        if ($apiKey) {
            $sources[] = ['wfp-api', fn () => $this->fetchWfpRecords($config['feed_url'], $apiKey)];
        }
        if ($bulletinUrl) {
            $sources[] = ['tanzania-bulletin', fn () => $this->fetchBulletinRecords($bulletinUrl)];
        }
        $sources[] = ['hdx-wfp', fn () => $this->fetchBulletinRecords($config['hdx_url'])];

        $rows = [];
        $source = 'regional-baseline-estimate';
        foreach ($sources as [$candidateSource, $fetch]) {
            try {
                $records = $fetch();
                $candidateRows = $this->normalizeRecords($records, $candidateSource);
                if ($candidateRows) {
                    $rows = $candidateRows;
                    $source = $candidateSource;
                    break;
                }

                Log::warning('Market price source returned no supported Tanzanian crop prices.', [
                    'source' => $candidateSource,
                ]);
            } catch (Throwable $exception) {
                Log::warning('Market price source failed; trying the next source.', [
                    'source' => $candidateSource,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        if (!$rows) {
            $rows = $this->regionalBaselineRows();
        }

        $now = now()->toIso8601String();
        $rows = array_map(fn (array $row) => array_merge($row, [
            'created_at' => $now,
            'updated_at' => $now,
        ]), $rows);

        foreach (array_chunk($rows, 500) as $batch) {
            DB::table('market_prices')->upsert(
                $batch,
                ['market_key', 'crop', 'price_date'],
                ['region', 'market', 'district', 'price_per_kg', 'currency', 'supply_status', 'source', 'updated_at']
            );
        }

        return [
            'source' => $source,
            'synced_count' => count($rows),
        ];
    }

    private function normalizeRecords(array $records, string $source): array
    {
        return collect($records)
            ->filter(fn ($record) => is_array($record))
            ->map(fn (array $record) => $this->normalizeRecord($record, $source))
            ->filter()
            ->keyBy(fn (array $row) => implode('|', [
                $row['market_key'],
                $row['crop'],
                $row['price_date'],
            ]))
            ->values()
            ->groupBy(fn (array $row) => $row['market_key'].'|'.$row['crop'])
            ->flatMap(fn ($series) => array_slice(
                $series->sortBy('price_date')->values()->all(),
                -14
            ))
            ->values()
            ->all();
    }

    private function regionalBaselineRows(): array
    {
        $markets = [
            ['Morogoro', 'Kilosa', 'Kilosa', 620, 1800, 2250, 1350],
            ['Morogoro', 'Ifakara', 'Ifakara', 600, 1750, 2200, 1400],
            ['Ruvuma', 'Songea', 'Songea', 500, 2350, 2550, 1300],
            ['Iringa', 'Makambako', 'Makambako', 500, 2450, 2150, 1500],
            ['Dodoma', 'Kongwa', 'Kibaigwa', 900, 2750, 2650, 1450],
            ['Dar es Salaam', 'Kinondoni', 'Tandale', 1000, 2900, 3400, 1800],
            ['Dar es Salaam', 'Ilala', 'Buguruni', 1025, 2700, 3125, 1750],
            ['Kagera', 'Bukoba Urban', 'Bukoba', 710, 2200, 1800, 1450],
            ['Kagera', 'Karagwe', 'Karagwe', 700, 2300, 1900, 1400],
            ['Mbeya', 'Mbarali', 'Mbarali', 620, 1950, 1850, 1300],
            ['Mwanza', 'Nyamagana', 'Igoma', 810, 2550, 2850, 1650],
        ];
        $crops = ['maize', 'rice', 'beans', 'sunflower'];
        $priceDate = now()->toDateString();
        $rows = [];

        foreach ($markets as [$region, $district, $market, $maize, $rice, $beans, $sunflower]) {
            foreach ([$maize, $rice, $beans, $sunflower] as $index => $price) {
                $rows[] = [
                    'market_key' => Str::limit(Str::slug($region.'-'.$market), 160, ''),
                    'region' => $region,
                    'market' => $market,
                    'district' => $district,
                    'crop' => $crops[$index],
                    'price_per_kg' => $price,
                    'currency' => 'TZS',
                    'supply_status' => 'Wastani',
                    'price_date' => $priceDate,
                    'source' => 'regional-baseline-estimate',
                ];
            }
        }

        return $rows;
    }

    private function fetchWfpRecords(string $url, string $apiKey): array
    {
        $response = Http::acceptJson()
            ->withHeaders(['APIKey' => $apiKey])
            ->timeout(5)
            ->get($url, ['country' => 'TZ']);
        $response->throw();

        return $this->extractRecords($response->json());
    }

    private function fetchBulletinRecords(string $url): array
    {
        $response = Http::timeout(5)->get($url);
        $response->throw();

        $contentType = Str::lower((string) $response->header('Content-Type'));
        if (Str::contains($contentType, ['json'])) {
            return $this->extractRecords($response->json());
        }

        if (Str::contains($contentType, ['csv']) || Str::endsWith(Str::lower($url), '.csv')) {
            return $this->parseCsv($response->body());
        }

        return $this->parseHtmlTables($response->body());
    }

    private function extractRecords(mixed $payload): array
    {
        if (!is_array($payload)) {
            throw new RuntimeException('The external price feed did not return valid JSON.');
        }

        foreach (['data', 'results', 'items', 'prices', 'records'] as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                return array_values($payload[$key]);
            }
        }

        return array_is_list($payload) ? $payload : [];
    }

    private function parseCsv(string $contents): array
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new RuntimeException('Unable to parse the configured market bulletin CSV.');
        }

        fwrite($stream, $contents);
        rewind($stream);
        $headers = fgetcsv($stream);
        if (!$headers) {
            fclose($stream);
            throw new RuntimeException('Market bulletin CSV is empty.');
        }

        $headers = array_map(fn ($header) => $this->normalizeHeader((string) $header), $headers);
        $columnMap = $this->bulletinColumnMap($headers);
        if (!isset($columnMap['crop'], $columnMap['market'], $columnMap['region'], $columnMap['price'])) {
            fclose($stream);
            throw new RuntimeException('Market bulletin CSV needs crop, market, region, and price columns.');
        }

        $records = [];
        while (($values = fgetcsv($stream)) !== false) {
            if (count($values) !== count($headers)) {
                continue;
            }
            $records[] = $this->recordFromColumns($columnMap, $values);
        }
        fclose($stream);

        return $records;
    }

    private function parseHtmlTables(string $html): array
    {
        $document = new DOMDocument();
        $previousErrors = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
        if (!$loaded) {
            throw new RuntimeException('Unable to parse the configured market bulletin HTML.');
        }

        $xpath = new DOMXPath($document);
        $records = [];
        foreach ($xpath->query('//table') ?: [] as $table) {
            $tableRows = $xpath->query('.//tr', $table);
            if (!$tableRows || $tableRows->length < 2) {
                continue;
            }

            $headers = [];
            foreach ($xpath->query('./th|./td', $tableRows->item(0)) ?: [] as $index => $header) {
                $headers[$index] = $this->normalizeHeader($header->textContent);
            }
            if (!$headers) {
                continue;
            }

            $columnMap = $this->bulletinColumnMap($headers);
            if (!isset($columnMap['crop'], $columnMap['market'], $columnMap['region'], $columnMap['price'])) {
                continue;
            }

            for ($rowIndex = 1; $rowIndex < $tableRows->length; $rowIndex++) {
                $cells = $xpath->query('./th|./td', $tableRows->item($rowIndex));
                if (!$cells || $cells->length < count($headers)) {
                    continue;
                }

                $values = [];
                foreach ($cells as $cell) {
                    $values[] = trim($cell->textContent);
                }
                $records[] = $this->recordFromColumns($columnMap, $values);
            }
        }

        if (!$records) {
            throw new RuntimeException('No recognizable crop, market, region, and price table was found in the bulletin.');
        }

        return $records;
    }

    private function normalizeHeader(string $header): string
    {
        return Str::of($header)
            ->lower()
            ->ascii()
            ->replaceMatches('/[^a-z0-9]+/', ' ')
            ->trim()
            ->toString();
    }

    private function bulletinColumnMap(array $headers): array
    {
        $patterns = [
            'crop' => '/\b(crop|commodity|product|zao|mazao)\b/',
            'market' => '/\b(soko|market)\b(?!\s*price)/',
            'region' => '/\b(region|mkoa|admin1)\b/',
            'district' => '/\b(district|wilaya|admin2)\b/',
            'price' => '/\b(price|bei)\b/',
            'unit' => '/\b(unit|kipimo|measure)\b/',
            'currency' => '/\b(currency|sarafu)\b/',
            'date' => '/\b(date|tarehe)\b/',
            'supply_status' => '/\b(supply|ugavi)\b/',
        ];
        $map = [];
        foreach ($headers as $index => $header) {
            foreach ($patterns as $field => $pattern) {
                if (preg_match($pattern, $header)) {
                    $map[$field] = $index;
                    break;
                }
            }
        }

        if (!isset($map['unit'])) {
            foreach ($headers as $index => $header) {
                if (!isset($map['price']) || $index !== $map['price']) {
                    continue;
                }

                if (preg_match('/(?:per\s*)?100\s*kg/', $header)) {
                    $map['unit_value'] = '100 kg';
                } elseif (preg_match('/(?:per\s*)?kg/', $header)) {
                    $map['unit_value'] = 'kg';
                }
            }
        }

        return $map;
    }

    private function recordFromColumns(array $columnMap, array $values): array
    {
        $record = [];
        foreach ($columnMap as $field => $columnIndex) {
            $record[$field] = is_int($columnIndex)
                ? trim((string) ($values[$columnIndex] ?? ''))
                : $columnIndex;
        }

        return $record;
    }

    private function normalizeRecord(array $record, string $source): ?array
    {
        $commodity = Str::lower((string) ($record['commodity'] ?? $record['product'] ?? $record['crop'] ?? $record['zao'] ?? ''));
        $crop = match (true) {
            Str::contains($commodity, 'maize flour') => null,
            Str::contains($commodity, ['maize', 'corn', 'mahindi']) => 'maize',
            Str::contains($commodity, ['rice', 'mpunga']) => 'rice',
            Str::contains($commodity, ['bean', 'maharage']) => 'beans',
            Str::contains($commodity, ['sunflower', 'alizeti']) => 'sunflower',
            default => null,
        };
        $market = trim((string) ($record['market'] ?? $record['market_name'] ?? $record['soko'] ?? ''));
        $regionValue = trim((string) ($record['admin1'] ?? $record['region'] ?? $record['mkoa'] ?? ''));
        $regionKey = Str::of($regionValue)
            ->lower()
            ->replaceMatches('/[^a-z]+/', ' ')
            ->replaceMatches('/\s+region$/', '')
            ->trim()
            ->toString();
        $region = self::REGION_ALIASES[$regionKey] ?? null;
        $district = trim((string) ($record['admin2'] ?? $record['district'] ?? $record['wilaya'] ?? ''));
        $price = $this->pricePerKg(
            $record['price'] ?? $record['value'] ?? $record['bei'] ?? null,
            $record['unit'] ?? $record['unit_value'] ?? $record['kipimo'] ?? null
        );
        $currency = strtoupper(trim((string) ($record['currency'] ?? $record['sarafu'] ?? 'TZS')));
        $date = $record['date'] ?? $record['price_date'] ?? $record['reference_date'] ?? $record['tarehe'] ?? now()->toDateString();

        if (!$crop || !$market || !$region || !$price || !in_array($currency, ['TZS', 'TSH'], true)) {
            return null;
        }

        try {
            $priceDate = Carbon::parse($date)->toDateString();
        } catch (Throwable) {
            return null;
        }

        return [
            'market_key' => Str::limit(Str::slug($region.'-'.$market), 160, ''),
            'region' => $region,
            'market' => Str::limit($market, 180, ''),
            'district' => $district ? Str::limit($district, 120, '') : null,
            'crop' => $crop,
            'price_per_kg' => $price,
            'currency' => 'TZS',
            'supply_status' => trim((string) ($record['supply_status'] ?? $record['supply'] ?? 'Wastani')) ?: 'Wastani',
            'price_date' => $priceDate,
            'source' => $source,
        ];
    }

    private function pricePerKg(mixed $price, mixed $unit): ?float
    {
        $normalizedPrice = strtoupper((string) $price);
        $normalizedPrice = str_replace([',', 'TZS', 'TSH', 'TSh', ' '], '', $normalizedPrice);
        if (!is_numeric($normalizedPrice)) {
            return null;
        }

        $amount = (float) $normalizedPrice;
        if ($amount <= 0) {
            return null;
        }

        $normalizedUnit = Str::lower(trim((string) $unit));
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:kg|kilograms?)/', $normalizedUnit, $matches)) {
            $quantityKg = (float) $matches[1];
        } elseif (preg_match('/^(kg|kilogram|kilograms|per kg|tzs\/kg)$/', $normalizedUnit)) {
            $quantityKg = 1;
        } elseif (preg_match('/(\d+(?:\.\d+)?)\s*(?:bag|gunia)/', $normalizedUnit, $matches)) {
            $quantityKg = (float) $matches[1] * 100;
        } else {
            return null;
        }

        return round($amount / $quantityKg, 2);
    }
}
