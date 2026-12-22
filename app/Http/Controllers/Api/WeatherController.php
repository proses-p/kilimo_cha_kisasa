<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Farm;
use App\Services\RecommendationService;
use App\Services\WeatherService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class WeatherController extends Controller
{
    //
    private WeatherService $weatherService;

    public function publicHero(Request $request)
    {
        $validated = $request->validate([
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|required_with:latitude|numeric|between:-180,180',
        ]);

        $latitude = isset($validated['latitude'])
            ? (float) $validated['latitude']
            : -6.8278;
        $longitude = isset($validated['longitude'])
            ? (float) $validated['longitude']
            : 37.6591;
        $locationName = isset($validated['latitude']) ? 'Eneo lako' : 'Morogoro';
        $cacheKey = 'public_hero_weather_'.round($latitude, 2).'_'.round($longitude, 2);

        $weather = Cache::remember($cacheKey, now()->addMinutes(15), function () use ($latitude, $longitude) {
            $response = Http::acceptJson()
                ->timeout(8)
                ->get('https://api.open-meteo.com/v1/forecast', [
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                    'current' => 'temperature_2m,relative_humidity_2m,wind_speed_10m,weather_code',
                    'temperature_unit' => 'celsius',
                    'wind_speed_unit' => 'kmh',
                    'timezone' => 'auto',
                ]);

            if ($response->failed()) {
                throw new \RuntimeException('Weather provider is unavailable.');
            }

            $data = $response->json();
            $current = $data['current'] ?? [];

            return [
                'temperature_c' => isset($current['temperature_2m'])
                    ? round((float) $current['temperature_2m'], 1)
                    : null,
                'humidity_percent' => isset($current['relative_humidity_2m'])
                    ? (int) $current['relative_humidity_2m']
                    : null,
                'wind_speed_kmh' => isset($current['wind_speed_10m'])
                    ? round((float) $current['wind_speed_10m'], 1)
                    : null,
                'weather_code' => isset($current['weather_code'])
                    ? (int) $current['weather_code']
                    : null,
                'condition' => $this->weatherCondition((int) ($current['weather_code'] ?? -1)),
                'recorded_at' => $current['time'] ?? null,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => [
                ...$weather,
                'location_name' => $locationName,
            ],
        ]);
    }

    private function weatherCondition(int $code): string
    {
        return match (true) {
            $code === 0 => 'Siku iliyoangavu',
            in_array($code, [1, 2, 3], true) => 'Mawingu kidogo',
            in_array($code, [45, 48], true) => 'Ukungu',
            in_array($code, [51, 53, 55, 56, 57], true) => 'Manyunya',
            in_array($code, [61, 63, 65, 66, 67, 80, 81, 82], true) => 'Mvua',
            in_array($code, [71, 73, 75, 77, 85, 86], true) => 'Theluji',
            in_array($code, [95, 96, 99], true) => 'Ngurumo',
            default => 'Hali ya hewa haiyuko wazi',
        };
    }

    public function __construct(WeatherService $weatherService, RecommendationService $recommendationService)
    {
        $this->weatherService = $weatherService;
        $this->recommendationService = $recommendationService;
    }

    public function current(Request $request, Farm $farm)
    {
        if ($farm->user_id !== $request->user()->id) {
            return response()->json([
                'success' => false,
                'message' => 'No option to change this farm',
            ], 403);
        }

        // make sure a farm has gps
        if (! $farm->latitude || ! $farm->longitude) {
            return response()->json([
                'success' => false,
                'message' => 'Shamba hili halina GPS. Hariri shamba na uweke latitude na longitude',
            ], 422);
        }

        try {
            $weather = $this->weatherService->getCurrentWeather(
                $farm->latitude,
                $farm->longitude
            );

            $recommendations = $this->recommendationService->generate(
                $weather,
                $farm
            );

            // ongeza ushauri wa kilimo
            $weather['farming_advice'] = $this->weatherService->getFarmingAdvice($weather);

            return response()->json([
                'success' => true,
                'farm' => $farm->name,
                'data' => $weather,
            ]);

            return response()->json([
                'success' => true,
                'data' => $weather,
                'recommendations' => $recommendations,
            ]);

        } catch (\Exception $e) {
            \Log::error('Weather Error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function forecast(Request $request, Farm $farm)
    {
        if ($farm->user_id !== $request->user()->id) {
            return response()->json([
                'success' => false,
                'message' => 'No option to change this farm',
            ], 403);
        }

        if (! $farm->latitude || ! $farm->longitude) {
            return response()->json([
                'success' => false,
                'message' => 'Shamba hili halina GPS. Hariri shamba na uweke latitude na longitude',
            ], 422);
        }

        try {
            $forecast = $this->weatherService->getForecast(
                $farm->latitude,
                $farm->longitude
            );

            return response()->json([
                'success' => true,
                'farm' => $farm->name,
                'data' => $forecast,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }
}
