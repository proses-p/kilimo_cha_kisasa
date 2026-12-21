<?php

namespace App\Console\Commands;

use App\Models\Cooperative;
use App\Models\CooperativeRuleVersion;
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

    private const DEFAULT_RULES = <<<'RULES'
Sheria za msingi za uanachama (muhtasari wa mfumo; si katiba rasmi ya ushirika):
1. Mwanachama atatoa taarifa sahihi kuhusu mazao na mavuno yake.
2. Kila mwanachama atafuata taratibu za ubora, upimaji na ukusanyaji zilizokubaliwa na kikundi.
3. Taarifa za mavuno, mauzo na makato zitatunzwa kwa uwazi na kurekebishwa kupitia utaratibu wa kikundi.
4. Mwanachama hatawasilisha taarifa za mavuno au uzito zisizo sahihi.
5. Mwanachama ataheshimu maamuzi halali ya kikundi na anaweza kujiondoa baada ya kutimiza wajibu wake uliopo.
RULES;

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
                                'proposed_membership_rules' => self::DEFAULT_RULES,
                                'verification_status' => 'verified',
                                'verification_notes' => 'Imelinganishwa na orodha ya umma ya TFC; si uthibitisho wa saini au ukaguzi wa ndani.',
                            ];
                        }

                        $cooperative = Cooperative::updateOrCreate(
                            ['registration_number' => $record['registration_number']],
                            $attributes
                        );

                        if (! $cooperative->ruleVersions()->exists()) {
                            CooperativeRuleVersion::create([
                                'cooperative_id' => $cooperative->id,
                                'created_by' => null,
                                'version' => 1,
                                'title' => 'Sheria za msingi za uanachama',
                                'rules' => $cooperative->proposed_membership_rules ?: self::DEFAULT_RULES,
                                'effective_at' => now(),
                            ]);
                        }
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

            return self::FAILURE;
        }

        $this->info("Imekamilika: {$imported} vyama vimesawazishwa kutoka kurasa {$pagesRead}; {$skipped} vimeachwa kwa kutokuwa vya kilimo au kukosa taarifa muhimu.");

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
