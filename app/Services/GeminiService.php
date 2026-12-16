<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class GeminiService
{
    private const PRIMARY_MODEL = 'gemini-3.5-flash-lite';
    private const FALLBACK_MODEL = 'gemini-3.5-flash';

    protected string $apiKey;

    public function __construct(?string $apiKey = null)
    {
        $this->apiKey = trim($apiKey ?? (config('services.gemini.key') ?: config('services.gemini.api_key') ?: env('GEMINI_API_KEY', '')));
    }

    public function models(): array
    {
        $this->ensureApiKey();
        $response = Http::timeout(30)
            ->withHeaders(['x-goog-api-key' => $this->apiKey])
            ->get('https://generativelanguage.googleapis.com/v1beta/models');
        $response->throw();

        return collect($response->json('models', []))
            ->filter(fn ($model) => in_array('generateContent', $model['supportedGenerationMethods'] ?? [], true))
            ->pluck('name')
            ->all();
    }

    public function generate(
        string $prompt,
        ?UploadedFile $image = null,
        ?string $imageBase64 = null,
        ?string $imageMimeType = null,
        ?string $systemInstruction = null
    ): string {
        $this->ensureApiKey();
        $parts = [['text' => $prompt]];
        $payload = ['contents' => [['parts' => $parts]]];

        if ($image || $imageBase64 !== null) {
            [$encodedImage, $mimeType] = $this->imagePayload($image, $imageBase64, $imageMimeType);
            $payload['systemInstruction'] = [
                'parts' => [[
                    'text' => $systemInstruction ?? implode("\n", [
                        'Wewe ni mtaalamu wa kilimo na mimea nchini Tanzania.',
                        'Jibu kwa Kiswahili wazi na chenye msaada; weka istilahi muhimu za kisayansi au kilimo kwenye mabano.',
                        'Kwa uchunguzi wa picha ya mmea, tumia vichwa hivi vitano vya Markdown:',
                        '## Aina ya Mmea (Plant Identification)',
                        '## Hali ya Afya / Ugonjwa Uliogunduliwa (Health Status / Disease or Pest)',
                        '## Dalili Zinazoonekana (Observed Symptoms)',
                        '## Matibabu na Udhibiti (Treatment & Control Options)',
                        '## Jinsi ya Kuepuka Ugonjwa Huu (Prevention & Agronomic Advice)',
                        'Toa utambuzi kwa tahadhari na usidai uhakika usioweza kuthibitishwa kwenye picha. Taja hatua salama na za vitendo.',
                        'Ikiwa picha si ya mmea/zao au ina ukungu kiasi cha kutotambua, sema hivyo kwa upole na umwombe mtumiaji apige picha iliyo wazi ya jani, shina au tunda.',
                    ]),
                ]],
            ];
            $payload['contents'][0]['parts'][] = [
                'inline_data' => [
                    'mime_type' => $mimeType,
                    'data' => $encodedImage,
                ],
            ];
        }

        $response = $this->requestModel(self::PRIMARY_MODEL, $payload);
        if ($this->shouldUseFallback($response)) {
            Log::warning('Primary Gemini model unavailable; retrying with fallback model.', [
                'primary_model' => self::PRIMARY_MODEL,
                'fallback_model' => self::FALLBACK_MODEL,
                'status' => $response->status(),
            ]);
            $response = $this->requestModel(self::FALLBACK_MODEL, $payload);
        }

        if (!$response->successful()) {
            $errorMessage = $response->json('error.message')
                ?: 'Gemini returned HTTP '.$response->status().'.';
            Log::error('Gemini Error', [
                'status' => $response->status(),
                'message' => $errorMessage,
            ]);
            throw new RuntimeException('Gemini request failed: '.$errorMessage, 502);
        }

        $text = collect($response->json('candidates.0.content.parts', []))
            ->pluck('text')
            ->filter(fn ($part) => is_string($part) && trim($part) !== '')
            ->implode("\n");

        if ($text === '') {
            $blockReason = $response->json('promptFeedback.blockReason');
            $finishReason = $response->json('candidates.0.finishReason');
            $reason = $blockReason ?: $finishReason;
            throw new RuntimeException(
                $reason
                    ? 'Gemini did not return text (reason: '.$reason.').'
                    : 'Gemini returned an empty response.'
            );
        }

        return $text;
    }

    private function requestModel(string $model, array $payload): Response
    {
        return Http::acceptJson()
            ->withHeaders(['x-goog-api-key' => $this->apiKey])
            ->timeout(60)
            ->post(
                'https://generativelanguage.googleapis.com/v1beta/models/'.$model.':generateContent',
                $payload
            );
    }

    private function shouldUseFallback(Response $response): bool
    {
        if ($response->successful()) {
            return false;
        }

        $errorMessage = strtolower((string) $response->json('error.message', ''));

        return $response->status() === 404 || str_contains($errorMessage, 'deprecated');
    }

    private function ensureApiKey(): void
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('GEMINI_API_KEY is not configured on the backend.', 503);
        }
    }

    private function imagePayload(
        ?UploadedFile $image,
        ?string $imageBase64,
        ?string $imageMimeType
    ): array {
        if ($image) {
            $mimeType = $image->getMimeType();
            if (!in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                throw new RuntimeException('Only JPEG, PNG, and WebP images are supported.');
            }
            $contents = file_get_contents($image->getRealPath());
            if ($contents === false) {
                throw new RuntimeException('Unable to read the uploaded image.');
            }

            return [base64_encode($contents), $mimeType];
        }

        if (!is_string($imageBase64)) {
            throw new RuntimeException('Image data is required.');
        }

        if (str_starts_with($imageBase64, 'data:')) {
            if (!preg_match('/^data:(image\/(?:jpeg|png|webp));base64,(.+)$/s', $imageBase64, $matches)) {
                throw new RuntimeException('The image base64 data URL is invalid.');
            }
            $imageMimeType = $matches[1];
            $imageBase64 = $matches[2];
        }

        if (!is_string($imageMimeType) || !in_array($imageMimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new RuntimeException('Only JPEG, PNG, and WebP images are supported.');
        }

        $decoded = base64_decode($imageBase64, true);
        if ($decoded === false || $decoded === '' || strlen($decoded) > 5 * 1024 * 1024) {
            throw new RuntimeException('The image base64 data is invalid.');
        }

        return [base64_encode($decoded), $imageMimeType];
    }
}
