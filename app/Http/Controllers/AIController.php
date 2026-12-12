<?php

namespace App\Http\Controllers;

use App\Services\AIContextService;
use App\Services\AIPromptService;
use App\Services\GeminiService;
use Illuminate\Http\Request;

class AIController extends Controller
{
    protected GeminiService $gemini;
    protected AIPromptService $prompt;
    protected AIContextService $context;

    public function __construct(
        GeminiService $gemini,
        AIPromptService $prompt,
        AIContextService $context
        )
    {
        $this->gemini = $gemini;
        $this->prompt = $prompt;
        $this->context = $context;

    }

    /*public function ask(Request $request)
    {
        $request->validate([
            'message' => 'required|string'
        ]);

        $user = auth()->user();

        // Allow unauthenticated users to use the public AI endpoint by
        // falling back to an empty context when no user is present.
        if ($user) {
            $context = $this->context->build($user);
        } else {
            $context = [
                'name' => 'Mteja',
                'farms' => [],
            ];
        }

        $prompt = $this->prompt->build(
            $context,
            $request->message
            );

        $response = $this->gemini->generate($prompt);


        return response()->json([
            'success' => true,
            'reply' => $response
        ]);
    }*/


    public function ask(Request $request)
    {
    $validated = $request->validate([
        'message' => 'nullable|string',
        'image' => 'nullable|image|mimes:jpeg,jpg,png,webp|max:5120',
        'image_base64' => 'nullable|string|max:7000000',
        'image_mime_type' => 'nullable|string|in:image/jpeg,image/png,image/webp',
    ]);

    try {
        $image = $request->file('image');
        $imageBase64 = $validated['image_base64'] ?? null;
        if (
            is_string($imageBase64)
            && !str_starts_with($imageBase64, 'data:')
            && empty($validated['image_mime_type'])
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Taja aina ya picha (image_mime_type) kwa data ya base64.',
            ], 422);
        }

        $message = trim($validated['message'] ?? '');
        if (!$image && !$imageBase64 && $message === '') {
            return response()->json([
                'success' => false,
                'message' => 'Tuma swali au picha ya mmea ili niweze kusaidia.',
            ], 422);
        }

        if ($message === '' && ($image || $imageBase64)) {
            $message = 'Chunguza picha hii ya mmea kwa kina';
        }

        $response = $this->gemini->generate(
            $message,
            $image,
            $imageBase64,
            $validated['image_mime_type'] ?? null
        );

        return response()->json([
            'success' => true,
            'reply' => $response
        ]);

    } catch (\Throwable $e) {

        \Log::error('AI ERROR', [
            'message' => $e->getMessage(),
        ]);

        return response()->json([
            'success' => false,
            'message' => $e->getMessage(),
        ], in_array($e->getCode(), [502, 503], true) ? $e->getCode() : 502);
    }
}

}
