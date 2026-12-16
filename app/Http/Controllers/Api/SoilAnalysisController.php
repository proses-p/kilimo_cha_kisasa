<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\GeminiService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JsonException;
use RuntimeException;

class SoilAnalysisController extends Controller
{
    public function analyze(Request $request, GeminiService $gemini)
    {
        $validated = $request->validate([
            'image' => 'required|image|mimes:jpeg,jpg,png,webp|max:5120',
        ]);

        $systemInstruction = implode("\n", [
            'Wewe ni mtaalamu wa udongo na kilimo cha Tanzania.',
            'Jibu kwa Kiswahili fasaha, kwa taarifa zinazofaa hali za kilimo nchini Tanzania.',
            'Chunguza picha na uthibitishe kwanza kama inaonyesha sampuli ya udongo.',
            'Rudisha JSON halali pekee: usitumie Markdown, code fence, au maandishi kabla/baada ya JSON.',
            'Tumia funguo hizi pekee na aina hizi: is_soil boolean; error_message string; soil_type string; recommended_crops array ya string au string; fertilizer_guide string; water_needs string; pests_and_control string.',
            'Picha ikiwa si ya udongo au haionekani vizuri, weka is_soil false, error_message ya Kiswahili inayomwomba mtumiaji apige picha iliyo wazi ya udongo, na thamani tupu kwenye sehemu nyingine.',
            'Usidai kuwa picha pekee inaweza kuthibitisha vipimo vya maabara; eleza mapendekezo kwa tahadhari na kwa matumizi ya mkulima.',
        ]);
        $prompt = implode("\n", [
            'Chambua sampuli ya udongo iliyo kwenye picha kwa kuzingatia kilimo cha Tanzania.',
            'Ikiwa ni udongo, toa jina linaloeleweka kwa mkulima (kwa mfano Udongo wa Tifutifu (Loam Soil)) na majibu mafupi lakini yenye manufaa kwa kila sehemu:',
            'Mazao yanayofaa kupandwa; mbolea zinazohitajika pamoja na namna ya matumizi; mahitaji ya maji na uhifadhi wa unyevu; wadudu wanaoweza kuathiri udongo/mazao, athari zao na udhibiti.',
            'Rudisha JSON yenye funguo zilizoainishwa kwenye maelekezo ya mfumo.',
        ]);

        try {
            $response = $gemini->generate(
                $prompt,
                $validated['image'],
                null,
                null,
                $systemInstruction
            );
        } catch (ConnectionException|RuntimeException $exception) {
            $status = in_array($exception->getCode(), [502, 503], true) ? $exception->getCode() : 502;
            Log::warning('Gemini soil analysis request failed.', [
                'status' => $status,
                'message' => $exception->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $exception->getMessage(),
            ], $status);
        }

        $start = strpos($response, '{');
        $end = strrpos($response, '}');
        if ($start === false || $end === false || $end < $start) {
            return $this->invalidResponse();
        }

        try {
            $analysis = json_decode(substr($response, $start, $end - $start + 1), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->invalidResponse();
        }

        if (
            !is_array($analysis)
            || !isset(
                $analysis['is_soil'],
                $analysis['error_message'],
                $analysis['soil_type'],
                $analysis['recommended_crops'],
                $analysis['fertilizer_guide'],
                $analysis['water_needs'],
                $analysis['pests_and_control']
            )
            || !is_bool($analysis['is_soil'])
            || !is_string($analysis['error_message'])
            || !is_string($analysis['soil_type'])
            || !(is_string($analysis['recommended_crops']) || is_array($analysis['recommended_crops']))
            || !is_string($analysis['fertilizer_guide'])
            || !is_string($analysis['water_needs'])
            || !is_string($analysis['pests_and_control'])
        ) {
            return $this->invalidResponse();
        }

        if (
            is_array($analysis['recommended_crops'])
            && collect($analysis['recommended_crops'])->contains(fn ($crop) => !is_string($crop))
        ) {
            return $this->invalidResponse();
        }

        return response()->json([
            'success' => true,
            'data' => [
                'is_soil' => $analysis['is_soil'],
                'error_message' => $analysis['error_message'],
                'soil_type' => $analysis['soil_type'],
                'recommended_crops' => $analysis['recommended_crops'],
                'fertilizer_guide' => $analysis['fertilizer_guide'],
                'water_needs' => $analysis['water_needs'],
                'pests_and_control' => $analysis['pests_and_control'],
            ],
        ]);
    }

    private function invalidResponse()
    {
        Log::warning('Gemini returned an invalid soil analysis JSON response.');

        return response()->json([
            'success' => false,
            'message' => 'AI haikurejesha uchambuzi halali wa udongo. Jaribu tena kwa picha iliyo wazi.',
        ], 502);
    }
}
