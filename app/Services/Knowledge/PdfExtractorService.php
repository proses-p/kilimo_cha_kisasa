<?php

namespace App\Services\Knowledge;

use Smalot\PdfParser\Parser;

class PdfExtractorService
{
    public function extract(string $path): string
    {
        $parser = new Parser();

        $pdf = $parser->parseFile($path);

        return trim($pdf->getText());
    }
}
