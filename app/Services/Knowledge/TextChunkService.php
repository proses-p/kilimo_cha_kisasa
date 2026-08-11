<?php

namespace App\Services\Knowledge;

class TextChunkService
{
    public function chunk(string $text, int $size = 1000): array
    {
        $text = preg_replace('/\s+/', ' ', $text);
        $chunks = [];
        $length = strlen($text);

        for ($i = 0; $i < $length; $i += $size)
            {
                $chunks[] = substr($text, $i, $size);
            }

            return $chunks;
    }
}
