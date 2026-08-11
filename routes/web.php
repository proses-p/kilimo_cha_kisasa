<?php

use App\Services\GeminiService;
use Illuminate\Support\Facades\Route;

use App\Services\Knowledge\PdfExtractorService;
use App\Services\Knowledge\TextChunkService;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    return view('welcome');
});

// test models
Route::get('/gemini-models', function (GeminiService $gemini) {
    return $gemini->models();
});


Route::get('/test-pdf', function (
    PdfExtractorService $pdf,
    TextChunkService $chunk
) {

    $text = $pdf->extract(
        storage_path('app/public/maize.pdf')
    );

    $chunks = $chunk->chunk($text);

    dd([
        'characters' => strlen($text),
        'chunks' => count($chunks),
        'first_chunk' => $chunks[0]
    ]);

});



