<?php

namespace App\Console\Commands;

use App\Models\KcpCropPrice;
use App\Services\PlatformNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\DomCrawler\Crawler;
use Throwable;

class SyncKcpCropPrices extends Command
{
    private const SOURCE_URL = 'https://kanzacapitalpartners.com/sw/markets/crops';

    private const SOURCE_NAME = 'Wizara ya Kilimo (KCP)';

    private const CROPS = [
        'mahindi' => 'maize',
        'mchele' => 'rice',
        'maharage' => 'beans',
        'mtama' => 'sorghum',
        'uwele' => 'millet-bulrush',
        'wimbi' => 'millet-finger',
        'viazi mviringo' => 'potatoes-irish',
    ];

    private const SWAHILI_MONTHS = [
        'januari' => 1,
        'februari' => 2,
        'machi' => 3,
        'aprili' => 4,
        'mei' => 5,
        'juni' => 6,
        'julai' => 7,
        'agosti' => 8,
        'septemba' => 9,
        'oktoba' => 10,
        'novemba' => 11,
        'desemba' => 12,
    ];

    protected $signature = 'prices:sync-kcp {--dry-run : Parse the official report without writing price records}';

    protected $description = 'Synchronize official weekly KCP crop wholesale prices and preserve price history.';

    public function handle(): int
    {
        try {
            $response = Http::connectTimeout(15)
                ->timeout(45)
                ->withHeaders(['User-Agent' => 'KilimoSmart market-price sync'])
                ->get(self::SOURCE_URL);
            $response->throw();

            [$recordedAt, $prices, $regionCount] = $this->parsePage($response->body());
            if (count($prices) < 22 * count(self::CROPS)) {
                $this->warn('Some crop-region observations were not reported; only published prices will be stored.');
            }
            if ($this->option('dry-run')) {
                $this->info(sprintf(
                    'KCP report parsed: %d prices, %d crops, %d table regions (%d with reported prices), reporting date %s. No records written.',
                    count($prices),
                    count(array_unique(array_column($prices, 'crop_name'))),
                    $regionCount,
                    count(array_unique(array_column($prices, 'region'))),
                    $recordedAt
                ));

                return self::SUCCESS;
            }

            $removedInvalidRows = DB::transaction(function () use ($prices, $recordedAt): int {
                $removedInvalidRows = KcpCropPrice::query()
                    ->where(function ($query): void {
                        $query->where('source_name', 'like', '%KCP%')
                            ->orWhere('source_name', 'like', '%Wizara%');
                    })
                    ->where('price_type', 'wholesale')
                    ->where(function ($query): void {
                        $query->whereNull('wholesale_price')
                            ->orWhere('wholesale_price', '<=', 0)
                            ->orWhere('wholesale_price', '>', 10000)
                            ->orWhere(function ($query): void {
                                $query->whereRaw('LOWER(crop_name) IN (?, ?)', ['maize', 'mahindi'])
                                    ->where(function ($query): void {
                                        $query->where('wholesale_price', '<', 200)
                                            ->orWhere('wholesale_price', '>', 2500);
                                    });
                            });
                    })
                    ->delete();

                foreach ($prices as $price) {
                    $previousPrice = KcpCropPrice::query()
                        ->where('crop_name', $price['crop_name'])
                        ->where('region', $price['region'])
                        ->where('price_type', 'wholesale')
                        ->whereDate('recorded_at', '<', $recordedAt)
                        ->orderByDesc('recorded_at')
                        ->value('wholesale_price');

                    $weeklyChange = $previousPrice !== null && (float) $previousPrice > 0
                        ? round((($price['wholesale_price'] - (float) $previousPrice) / (float) $previousPrice) * 100, 2)
                        : null;

                    KcpCropPrice::updateOrCreate(
                        [
                            'crop_name' => $price['crop_name'],
                            'region' => $price['region'],
                            'price_type' => 'wholesale',
                            'recorded_at' => $recordedAt,
                        ],
                        [
                            'wholesale_price' => $price['wholesale_price'],
                            'source_name' => self::SOURCE_NAME,
                            'weekly_change_percent' => $price['weekly_change_percent'] ?? $weeklyChange,
                        ]
                    );
                }

                return $removedInvalidRows;
            });

            $this->info(sprintf(
                'Synchronized %d KCP wholesale prices for %s; removed %d invalid KCP rows.',
                count($prices),
                $recordedAt,
                $removedInvalidRows
            ));
            PlatformNotificationService::notifyAdmins(
                'Sasisho la Bei Limetekelezwa',
                "Bei za KCP zimesawazishwa kwa tarehe {$recordedAt}; rekodi ".count($prices).' zimehifadhiwa.',
                'sync_completed',
                '/admin/market',
            );

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('KCP price sync failed: '.$exception->getMessage());
            PlatformNotificationService::notifyAdmins(
                'Sasisho la Bei Limepata Tatizo',
                'Usasishaji wa bei za KCP umeshindwa. Angalia kumbukumbu za mfumo kwa maelezo.',
                'sync_failed',
                '/admin/market',
            );

            return self::FAILURE;
        }
    }

    private function parsePage(string $html): array
    {
        $crawler = new Crawler($html, self::SOURCE_URL);
        $description = (string) ($crawler->filter('meta[property="og:description"]')->count()
            ? $crawler->filter('meta[property="og:description"]')->attr('content')
            : '');
        if ($description === '') {
            $description = (string) ($crawler->filter('meta[name="description"]')->count()
                ? $crawler->filter('meta[name="description"]')->attr('content')
                : '');
        }
        $recordedAt = $this->reportingDate($description);

        foreach ($crawler->filter('table')->each(fn (Crawler $table) => $table) as $table) {
            $headerRows = $table->filter('thead tr');
            if ($headerRows->count() === 0) {
                continue;
            }

            $headers = $headerRows->first()->filter('th, td')->each(
                fn (Crawler $cell) => $this->normalize($cell->text('', true))
            );
            $regionColumn = array_search('mkoa', $headers, true);
            if ($regionColumn === false) {
                continue;
            }

            $cropColumns = [];
            foreach ($headers as $index => $header) {
                if (isset(self::CROPS[$header])) {
                    $cropColumns[$index] = self::CROPS[$header];
                }
            }
            if (count($cropColumns) !== count(self::CROPS)) {
                continue;
            }

            $prices = [];
            $regions = [];
            foreach ($table->filter('tbody tr')->each(fn (Crawler $row) => $row) as $row) {
                $cells = $row->filter('th, td')->each(fn (Crawler $cell) => $cell);
                if (count($cells) !== count($headers)) {
                    continue;
                }

                $region = trim($cells[$regionColumn]->text('', true));
                $normalizedRegion = $this->normalize($region);
                if ($normalizedRegion === '' || in_array($normalizedRegion, ['wastani wa kitaifa', 'tanzania'], true)) {
                    continue;
                }
                $regions[$normalizedRegion] = $region;

                foreach ($cropColumns as $column => $cropName) {
                    $parsedPrice = $this->parsePrice($cells[$column], $cropName, $region);
                    if ($parsedPrice === null) {
                        continue;
                    }

                    $prices[] = [
                        'crop_name' => $cropName,
                        'region' => $region,
                        'wholesale_price' => $parsedPrice['price'],
                        'weekly_change_percent' => $parsedPrice['weekly_change_percent'],
                    ];
                }
            }

            if (count($regions) !== 22 || $prices === []) {
                throw new RuntimeException(
                    'KCP page structure changed: expected the 22-region, seven-crop table; no prices were written.'
                );
            }

            return [$recordedAt, $prices, count($regions)];
        }

        throw new RuntimeException('Could not find the KCP table containing all seven crops and regional prices.');
    }

    private function reportingDate(string $description): string
    {
        if (! preg_match('/\bhadi\s+(\d{1,2})\s+([\p{L}]+)\s+(20\d{2})/iu', $description, $matches)) {
            throw new RuntimeException('Could not determine the official reporting date from the KCP page.');
        }

        $month = self::SWAHILI_MONTHS[Str::lower($matches[2])] ?? null;
        if ($month === null) {
            throw new RuntimeException('The KCP page reported an unrecognized Swahili month.');
        }

        return Carbon::createFromDate((int) $matches[3], $month, (int) $matches[1])->toDateString();
    }

    private function parsePrice(Crawler $cell, string $cropName, string $region): ?array
    {
        $strong = $cell->filter('strong');
        if ($strong->count() === 0) {
            return null;
        }

        $rawPrice = trim($strong->first()->text('', true));
        if (! preg_match('/^([\d,]+(?:\.\d+)?)/', $rawPrice, $matches)) {
            return null;
        }

        $price = (float) str_replace(',', '', $matches[0]);
        if (! is_finite($price)
            || $price <= 0
            || $price > 10000
            || ($cropName === 'maize' && ($price < 200 || $price > 2500))) {
            throw new RuntimeException(sprintf(
                'Rejected implausible KCP price for %s in %s: %s TZS/kg.',
                $cropName,
                $region,
                $matches[0]
            ));
        }

        return [
            'price' => round($price, 2),
            'weekly_change_percent' => $this->parseWeeklyChange($cell),
        ];
    }

    private function parseWeeklyChange(Crawler $cell): ?float
    {
        $remainingText = implode(' ', $cell->filterXPath('.//text()[not(ancestor::strong)]')->each(
            fn (Crawler $textNode): string => $textNode->text('', true)
        ));
        $remainingText = str_replace('−', '-', $remainingText);

        if (! preg_match('/([+-]?\s*\d+(?:\.\d+)?)\s*%/u', $remainingText, $matches)) {
            return null;
        }

        return (float) str_replace(' ', '', $matches[1]);
    }

    private function normalize(string $value): string
    {
        return Str::of($value)
            ->ascii()
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/', ' ')
            ->trim()
            ->squish()
            ->toString();
    }
}
