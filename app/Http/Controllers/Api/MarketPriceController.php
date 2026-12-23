<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KcpCropPrice;
use App\Models\MarketPrice;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MarketPriceController extends Controller
{
    private const CROP_ALIASES = [
        'maize' => ['maize', 'maize-white', 'corn', 'mahindi'],
        'rice' => ['rice', 'paddy', 'mpunga', 'mchele'],
        'beans' => ['beans', 'bean', 'beans-dry', 'beans-green', 'beans-spotted', 'maharage'],
        'sunflower' => ['sunflower', 'alizeti'],
        'sorghum' => ['sorghum', 'mtama'],
        'millet-bulrush' => ['millet-bulrush', 'uwele', 'bulrush millet'],
        'millet-finger' => ['millet-finger', 'wimbi', 'finger millet'],
        'potatoes-irish' => ['potatoes-irish', 'viazi mviringo', 'irish potatoes'],
    ];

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
        $latestEffectiveDates = DB::table('market_prices')
            ->select('market_key', 'crop', 'price_type')
            ->selectRaw('MAX(COALESCE(recorded_at, price_date, updated_at, created_at)) as latest_at')
            ->groupBy('market_key', 'crop', 'price_type');

        $marketRows = MarketPrice::query()
            ->joinSub($latestEffectiveDates, 'latest_prices', function ($join) {
                $join->on('latest_prices.market_key', '=', 'market_prices.market_key')
                    ->on('latest_prices.crop', '=', 'market_prices.crop')
                    ->on('latest_prices.price_type', '=', 'market_prices.price_type');
            })
            ->whereRaw('COALESCE(market_prices.recorded_at, market_prices.price_date, market_prices.updated_at, market_prices.created_at) = latest_prices.latest_at')
            ->select('market_prices.*')
            ->selectSub(function (Builder $query) {
                $query->from('market_prices as previous_prices')
                    ->selectRaw("
                        CASE previous_prices.price_type
                            WHEN 'farm_gate' THEN previous_prices.farm_gate_price
                            WHEN 'retail' THEN previous_prices.retail_price
                            ELSE COALESCE(previous_prices.wholesale_price, previous_prices.price_per_kg)
                        END
                    ")
                    ->whereColumn('previous_prices.market_key', 'market_prices.market_key')
                    ->whereColumn('previous_prices.crop', 'market_prices.crop')
                    ->whereColumn('previous_prices.price_type', 'market_prices.price_type')
                    ->whereRaw('COALESCE(previous_prices.recorded_at, previous_prices.price_date, previous_prices.updated_at, previous_prices.created_at) < COALESCE(market_prices.recorded_at, market_prices.price_date, market_prices.updated_at, market_prices.created_at)')
                    ->orderByRaw('COALESCE(previous_prices.recorded_at, previous_prices.price_date, previous_prices.updated_at, previous_prices.created_at) DESC')
                    ->limit(1);
            }, 'previous_tier_price')
            ->orderBy('market_prices.region')
            ->orderBy('market_prices.market')
            ->orderBy('market_prices.crop')
            ->get();

        $legacyRecords = [];
        foreach ($marketRows as $row) {
            foreach ($this->transformLegacyRow($row) as $record) {
                $key = implode('|', [
                    $record['market_key'],
                    $record['crop_name'],
                    $record['price_type'],
                ]);
                if (! isset($legacyRecords[$key])
                    || $record['recorded_at'] > $legacyRecords[$key]['recorded_at']) {
                    $legacyRecords[$key] = $record;
                }
            }
        }

        $latestKcpDates = DB::table('kcp_crop_prices')
            ->select('crop_name', 'region', 'price_type')
            ->selectRaw('MAX(recorded_at) as latest_at')
            ->whereNotNull('wholesale_price')
            ->where('wholesale_price', '>', 0)
            ->groupBy('crop_name', 'region', 'price_type');
        $kcpRows = KcpCropPrice::query()
            ->joinSub($latestKcpDates, 'latest_kcp_prices', function ($join) {
                $join->on('latest_kcp_prices.crop_name', '=', 'kcp_crop_prices.crop_name')
                    ->on('latest_kcp_prices.region', '=', 'kcp_crop_prices.region')
                    ->on('latest_kcp_prices.price_type', '=', 'kcp_crop_prices.price_type')
                    ->on('latest_kcp_prices.latest_at', '=', 'kcp_crop_prices.recorded_at');
            })
            ->select('kcp_crop_prices.*')
            ->whereNotNull('kcp_crop_prices.wholesale_price')
            ->where('kcp_crop_prices.wholesale_price', '>', 0)
            ->selectSub(function (Builder $query) {
                $query->from('kcp_crop_prices as previous_prices')
                    ->select('wholesale_price')
                    ->whereColumn('previous_prices.crop_name', 'kcp_crop_prices.crop_name')
                    ->whereColumn('previous_prices.region', 'kcp_crop_prices.region')
                    ->whereColumn('previous_prices.price_type', 'kcp_crop_prices.price_type')
                    ->whereColumn('previous_prices.recorded_at', '<', 'kcp_crop_prices.recorded_at')
                    ->orderByDesc('previous_prices.recorded_at')
                    ->limit(1);
            }, 'previous_tier_price')
            ->orderByDesc('kcp_crop_prices.recorded_at')
            ->get();

        $records = array_merge(
            array_values($legacyRecords),
            $kcpRows->map(fn (KcpCropPrice $row) => $this->transformKcpRow($row))->all()
        );
        $latestByCropRegion = [];
        foreach ($records as $record) {
            $key = implode('|', [
                $this->canonicalCropName($record['crop_name']),
                $this->normalizedRegion($record['region']),
                $record['price_type'],
            ]);
            $current = $latestByCropRegion[$key] ?? null;
            $recordDate = (string) ($record['recorded_at'] ?? '');
            $currentDate = (string) ($current['recorded_at'] ?? '');
            $sameDatePreferKcp = $current !== null
                && $recordDate === $currentDate
                && $record['record_source'] === 'kcp'
                && $current['record_source'] !== 'kcp';

            if ($current === null || $recordDate > $currentDate || $sameDatePreferKcp) {
                $latestByCropRegion[$key] = $record;
            }
        }
        $records = array_values($latestByCropRegion);
        usort($records, fn (array $left, array $right) =>
            strcmp((string) $right['recorded_at'], (string) $left['recorded_at'])
        );

        return response()->json([
            'success' => true,
            'data' => $records,
            'meta' => [
                'source' => 'database',
                'updated_at' => collect($records)->max('updated_at'),
                'count' => count($records),
            ],
        ]);
    }

    public function history(Request $request)
    {
        $validated = $request->validate([
            'crop_name' => 'required|string|max:60',
            'region' => 'required|string|max:120',
            'market_key' => 'nullable|string|max:160',
            'record_source' => 'nullable|in:market,kcp',
            'price_type' => 'nullable|in:wholesale,farm_gate,retail',
        ]);
        $cropTerms = $this->cropSearchTerms($validated['crop_name']);
        $kcpQuery = KcpCropPrice::query()
            ->whereIn('crop_name', $cropTerms)
            ->where('region', $validated['region'])
            ->whereNotNull('wholesale_price')
            ->where('wholesale_price', '>', 0)
            ->select('kcp_crop_prices.*')
            ->selectSub(function (Builder $query) {
                $query->from('kcp_crop_prices as previous_prices')
                    ->select('wholesale_price')
                    ->whereColumn('previous_prices.crop_name', 'kcp_crop_prices.crop_name')
                    ->whereColumn('previous_prices.region', 'kcp_crop_prices.region')
                    ->whereColumn('previous_prices.price_type', 'kcp_crop_prices.price_type')
                    ->whereColumn('previous_prices.recorded_at', '<', 'kcp_crop_prices.recorded_at')
                    ->orderByDesc('previous_prices.recorded_at')
                    ->limit(1);
            }, 'previous_tier_price')
            ->orderByDesc('recorded_at');
        if (! empty($validated['price_type'])) {
            $kcpQuery->where('price_type', $validated['price_type']);
        }
        $kcpRecords = $kcpQuery->get()
            ->map(fn (KcpCropPrice $row) => $this->transformKcpRow($row))
            ->all();

        $marketQuery = MarketPrice::query()
            ->whereIn(DB::raw('LOWER(crop)'), $cropTerms)
            ->where('region', $validated['region'])
            ->select('market_prices.*')
            ->selectSub(function (Builder $query) {
                $query->from('market_prices as previous_prices')
                    ->selectRaw("
                        CASE previous_prices.price_type
                            WHEN 'farm_gate' THEN previous_prices.farm_gate_price
                            WHEN 'retail' THEN previous_prices.retail_price
                            ELSE COALESCE(previous_prices.wholesale_price, previous_prices.price_per_kg)
                        END
                    ")
                    ->whereColumn('previous_prices.market_key', 'market_prices.market_key')
                    ->whereColumn('previous_prices.crop', 'market_prices.crop')
                    ->whereColumn('previous_prices.price_type', 'market_prices.price_type')
                    ->whereRaw('COALESCE(previous_prices.recorded_at, previous_prices.price_date, previous_prices.updated_at, previous_prices.created_at) < COALESCE(market_prices.recorded_at, market_prices.price_date, market_prices.updated_at, market_prices.created_at)')
                    ->orderByRaw('COALESCE(previous_prices.recorded_at, previous_prices.price_date, previous_prices.updated_at, previous_prices.created_at) DESC')
                    ->limit(1);
            }, 'previous_tier_price')
            ->orderByRaw('COALESCE(recorded_at, price_date, updated_at, created_at) DESC');
        $marketRecords = $marketQuery->get()
            ->flatMap(fn (MarketPrice $row) => $this->transformLegacyRow($row))
            ->when(! empty($validated['price_type']), fn ($rows) => $rows->where('price_type', $validated['price_type']))
            ->values()
            ->all();
        $records = array_merge($kcpRecords, $marketRecords);
        usort($records, fn (array $left, array $right) =>
            strcmp((string) $right['recorded_at'], (string) $left['recorded_at'])
        );

        return response()->json([
            'success' => true,
            'data' => $records,
            'meta' => ['count' => count($records)],
        ]);
    }

    private function transformLegacyRow(MarketPrice $row): array
    {
        $recordedAt = $row->recorded_at?->toDateString()
            ?: $row->price_date?->toDateString()
            ?: $this->dateOnly($row->updated_at ?: $row->created_at);
        $tiers = [
            'wholesale' => $this->positivePrice(
                $row->wholesale_price,
                $row->price_type === 'wholesale' ? $row->price_per_kg : null
            ),
            'farm_gate' => $this->positivePrice(
                $row->farm_gate_price,
                $row->price_type === 'farm_gate' ? $row->price_per_kg : null
            ),
            'retail' => $this->positivePrice(
                $row->retail_price,
                $row->price_type === 'retail' ? $row->price_per_kg : null
            ),
        ];
        if (! array_filter($tiers)) {
            $fallbackTier = in_array($row->price_type, ['wholesale', 'farm_gate', 'retail'], true)
                ? $row->price_type
                : 'wholesale';
            $tiers[$fallbackTier] = $this->positivePrice($row->price_per_kg);
        }

        $records = [];
        foreach ($tiers as $tier => $price) {
            if ($price === null) {
                continue;
            }
            $previous = $row->price_type === $tier
                ? $this->positivePrice($row->previous_tier_price)
                : null;
            $change = $row->price_type === $tier && $row->weekly_change_percent !== null
                ? (float) $row->weekly_change_percent
                : ($previous !== null ? (($price - $previous) / $previous) * 100 : null);

            $records[] = $this->priceRecord([
                'id' => (string) $row->id,
                'market_key' => (string) $row->market_key,
                'crop_name' => (string) $row->crop,
                'region' => (string) $row->region,
                'market_name' => (string) ($row->market ?: $row->district ?: $row->region),
                'district' => $row->district,
                'price_type' => $tier,
                'wholesale_price' => $tiers['wholesale'],
                'farm_gate_price' => $tiers['farm_gate'],
                'retail_price' => $tiers['retail'],
                'display_price_per_kg' => $price,
                'previous_price_per_kg' => $previous,
                'weekly_change_percent' => $change,
                'recorded_at' => $recordedAt,
                'source_name' => $row->source_name ?: $row->source,
                'record_source' => 'market',
                'currency' => $row->currency,
                'updated_at' => $this->dateTimeString($row->updated_at),
                'price_per_kg' => (float) $price,
                'price_date' => $recordedAt,
                'previous_price' => $previous,
            ]);
        }

        return $records;
    }

    private function transformKcpRow(KcpCropPrice $row): array
    {
        $price = match ($row->price_type) {
            'farm_gate' => $this->positivePrice($row->farm_gate_price),
            'retail' => $this->positivePrice($row->retail_price),
            default => $this->positivePrice($row->wholesale_price),
        };
        if ($price === null) {
            throw new \RuntimeException('A KCP price row has no positive value for its declared tier.');
        }
        $previous = $this->positivePrice($row->previous_tier_price);
        $change = $previous !== null
            ? (($price - $previous) / $previous) * 100
            : ($row->weekly_change_percent !== null ? (float) $row->weekly_change_percent : null);
        $recordedAt = $row->recorded_at?->toDateString();
        $marketKey = 'kcp:'.Str::slug($row->region);

        return $this->priceRecord([
            'id' => 'kcp-'.$row->id,
            'market_key' => $marketKey,
            'crop_name' => $row->crop_name,
            'region' => $row->region,
            'market_name' => $row->region,
            'district' => null,
            'price_type' => $row->price_type,
            'wholesale_price' => $row->wholesale_price !== null ? (float) $row->wholesale_price : null,
            'farm_gate_price' => $row->farm_gate_price !== null ? (float) $row->farm_gate_price : null,
            'retail_price' => $row->retail_price !== null ? (float) $row->retail_price : null,
            'display_price_per_kg' => $price,
            'previous_price_per_kg' => $previous,
            'weekly_change_percent' => $change,
            'recorded_at' => $recordedAt,
            'source_name' => $row->source_name,
            'record_source' => 'kcp',
            'currency' => 'TZS',
            'updated_at' => $this->dateTimeString($row->updated_at),
            'price_per_kg' => (float) $price,
            'price_date' => $recordedAt,
            'previous_price' => $previous,
        ]);
    }

    private function priceRecord(array $record): array
    {
        $record['price_per_100kg_bag'] = round($record['display_price_per_kg'] * 100, 2);
        $record['recorded_at_label'] = $record['recorded_at']
            ? $this->swahiliDate($record['recorded_at'])
            : 'Tarehe haijapatikana';
        $record['weekly_change_label'] = $record['weekly_change_percent'] === null
            ? null
            : sprintf('%s%.1f%%', $record['weekly_change_percent'] > 0 ? '+' : '', $record['weekly_change_percent']);

        return $record;
    }

    private function positivePrice(mixed ...$values): ?float
    {
        foreach ($values as $value) {
            if (is_numeric($value) && (float) $value > 0) {
                return (float) $value;
            }
        }

        return null;
    }

    private function cropSearchTerms(string $crop): array
    {
        $canonical = $this->canonicalCropName($crop);

        return self::CROP_ALIASES[$canonical] ?? [$canonical];
    }

    private function canonicalCropName(string $crop): string
    {
        $normalized = Str::of($crop)
            ->ascii()
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/', ' ')
            ->squish()
            ->toString();
        $slug = str_replace(' ', '-', $normalized);

        foreach (self::CROP_ALIASES as $canonical => $aliases) {
            if (in_array($normalized, $aliases, true) || in_array($slug, $aliases, true)) {
                return $canonical;
            }
        }

        return $slug;
    }

    private function normalizedRegion(string $region): string
    {
        return Str::of($region)
            ->ascii()
            ->lower()
            ->replaceMatches('/\bregion\b/', ' ')
            ->replaceMatches('/[^a-z0-9]+/', ' ')
            ->squish()
            ->toString();
    }

    private function dateOnly(mixed $value): ?string
    {
        return $value ? Carbon::parse($value)->toDateString() : null;
    }

    private function dateTimeString(mixed $value): ?string
    {
        return $value ? Carbon::parse($value)->toIso8601String() : null;
    }

    private function swahiliDate(string $date): string
    {
        $monthLabels = ['Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ago', 'Sep', 'Okt', 'Nov', 'Des'];
        $value = Carbon::parse($date);

        return $value->day.' '.$monthLabels[$value->month - 1].' '.$value->year;
    }
}
