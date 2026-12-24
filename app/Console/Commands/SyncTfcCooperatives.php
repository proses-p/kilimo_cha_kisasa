<?php

namespace App\Console\Commands;

use App\Models\Cooperative;
use App\Services\PlatformNotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\DomCrawler\Crawler;
use Throwable;

class SyncTfcCooperatives extends Command
{
    protected $signature = 'cooperatives:sync-tfc';

    protected $description = 'Synchronize agricultural cooperative listings from the TFC member directory.';

    private const DIRECTORY_URL = 'https://ushirika.co.tz/member-directory';

    public function handle(): int
    {
        $imported = 0;
        $skipped = 0;
        $pagesRead = 0;

        try {
            for ($page = 1; $page <= 12; $page++) {
                $response = Http::withHeaders([
                    'User-Agent' => 'KilimoCooperativeDirectorySync/1.0 (+https://ushirika.co.tz)',
                    'Accept' => 'text/html,application/xhtml+xml',
                ])->timeout(30)->get(self::DIRECTORY_URL, ['page' => $page])->throw();

                $crawler = new Crawler($response->body(), self::DIRECTORY_URL);
                $cards = $crawler->filter('article.card-hover');

                if ($cards->count() === 0) {
                    if ($page === 1) {
                        throw new \RuntimeException('No cooperative cards found on the first TFC directory page.');
                    }
                    break;
                }

                $pagesRead++;
                $pageImported = 0;
                $cards->each(function (Crawler $card) use (&$imported, &$skipped, &$pageImported) {
                    $record = $this->parseCard($card);
                    if (! $record || ! $this->isAgricultural($record)) {
                        $skipped++;

                        return;
                    }

                    DB::transaction(function () use ($record) {
                        $existing = Cooperative::withTrashed()
                            ->where('registration_number', $record['registration_number'])
                            ->first();

                        if ($existing?->trashed()) {
                            $existing->restore();
                        }

                        $isNew = ! $existing;
                        $attributes = [
                            'name' => $record['name'],
                            'region' => $record['region'],
                            'category' => $record['category'],
                            'members_count' => $record['members_count'],
                            'economic_activities' => $record['economic_activities'],
                            'source' => 'TFC Directory',
                        ];

                        if ($isNew) {
                            $attributes += [
                                'description' => 'Taarifa za msingi zimetolewa kwenye TFC Member Directory. Wilaya, kijiji, viongozi na saini rasmi hazijaainishwa na chanzo.',
                                'district' => 'Haijatajwa',
                                'village' => 'Haijatajwa',
                                'primary_crops' => $record['activities'],
                                'proposed_membership_rules' => null,
                                'verification_status' => 'pending_verification',
                                'verification_notes' => 'Imetambuliwa kwenye orodha ya umma ya TFC; inahitaji ukaguzi wa ndani kabla ya kuthibitishwa.',
                            ];
                        }

                        Cooperative::updateOrCreate(
                            ['registration_number' => $record['registration_number']],
                            $attributes
                        );
                    });

                    $imported++;
                    $pageImported++;
                });

                $this->info("Ukurasa {$page}: {$pageImported} vyama vya kilimo vimesawazishwa.");

                if ($page < 12) {
                    usleep(300000);
                }
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Usawazishaji wa TFC umeshindwa: '.$exception->getMessage());
            PlatformNotificationService::notifyAdmins(
                'Sasisho la Vyama Limepata Tatizo',
                'Usawazishaji wa orodha ya TFC umeshindwa. Angalia kumbukumbu za mfumo kwa maelezo.',
                'sync_failed',
                '/admin/cooperatives',
            );

            return self::FAILURE;
        }

        $this->info("Imekamilika: {$imported} vyama vimesawazishwa kutoka kurasa {$pagesRead}; {$skipped} vimeachwa kwa kutokuwa vya kilimo au kukosa taarifa muhimu.");
        PlatformNotificationService::notifyAdmins(
            'Sasisho la Vyama Limetekelezwa',
            "Usawazishaji wa TFC umekamilika: {$imported} vyama vimesawazishwa kutoka kurasa {$pagesRead}.",
            'sync_completed',
            '/admin/cooperatives',
        );

        return self::SUCCESS;
    }

    private function parseCard(Crawler $card): ?array
    {
        $name = trim($card->filter('h3')->count() ? $card->filter('h3')->text('') : '');
        $category = trim($card->filter('span')->count() ? $card->filter('span')->first()->text('') : '');
        $fields = [];

        $card->filter('p')->each(function (Crawler $node) use (&$fields) {
            $text = trim($node->text(''));
            if (preg_match('/^([^:]+):\s*(.*)$/u', $text, $matches)) {
                $fields[mb_strtolower(trim($matches[1]))] = trim($matches[2]);
            }
        });

        $registrationNumber = $fields['registration no.'] ?? $fields['registration no'] ?? null;
        $region = $fields['region'] ?? null;
        if (! $name || ! $category || ! $registrationNumber || ! $region) {
            return null;
        }

        $memberDigits = preg_replace('/\D+/', '', $fields['members'] ?? '');
        $activitiesText = $fields['economic activities'] ?? '';
        $activities = array_values(array_filter(array_map('trim', explode(',', $activitiesText))));

        return [
            'name' => $name,
            'category' => $category,
            'registration_number' => $registrationNumber,
            'region' => $region,
            'members_count' => $memberDigits === '' ? 0 : (int) $memberDigits,
            'economic_activities' => $activitiesText,
            'activities' => $activities,
        ];
    }

    private function isAgricultural(array $record): bool
    {
        $category = mb_strtolower($record['category']);
        if (str_contains($category, 'amcos') || str_contains($category, 'agricultural')) {
            return true;
        }

        $activities = mb_strtolower($record['economic_activities']);

        return (bool) preg_match(
            '/\b(agricultur\p{L}*|farm\p{L}*|crop\p{L}*|maize|corn|sunflower|beans?|horticultur\p{L}*|coffee|avocado|rice|cotton|fish|dairy|milk|livestock|sesame|cashew|sugarcane|tea|wheat|sorghum|cassava|cocoa|tobacco|honey|inputs distribution)\b/iu',
            $activities
        );
    }
}
