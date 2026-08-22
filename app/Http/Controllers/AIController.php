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
    try {

        $request->validate([
            'message' => 'required|string'
        ]);

        $response = $this->gemini->generate(
            $request->message
        );

        return response()->json([
            'success' => true,
            'reply' => $response
        ]);

    } catch (\Throwable $e) {

        \Log::error('AI ERROR', [
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString(),
        ]);

        return response()->json([
            'success' => false,
            'message' => $e->getMessage(),
        ], 500);
    }
}

}
