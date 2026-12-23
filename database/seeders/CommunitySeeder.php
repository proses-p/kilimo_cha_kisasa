<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CommunitySeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $communities = [
            [
                'slug' => 'kilimo-cha-mahindi-nafaka',
                'name' => 'Kilimo cha Mahindi & Nafaka',
                'short_name' => 'Mahindi & Nafaka',
                'category' => 'Kilimo',
                'description' => 'Jadili mbinu za uzalishaji, magonjwa na masoko ya mahindi na nafaka.',
                'image_url' => 'https://images.unsplash.com/photo-1500382017468-9049fed747ef?auto=format&fit=crop&w=240&q=80',
                'sort_order' => 1,
            ],
            [
                'slug' => 'ufugaji-kuku-ngombe',
                'name' => "Ufugaji wa Kuku & Ng'ombe",
                'short_name' => 'Ufugaji',
                'category' => 'Ufugaji',
                'description' => 'Shirikishana uzoefu kuhusu afya, lishe na uzalishaji wa mifugo.',
                'image_url' => 'https://images.unsplash.com/photo-1500595046743-cd271d694d30?auto=format&fit=crop&w=240&q=80',
                'sort_order' => 2,
            ],
            [
                'slug' => 'uvuvi-mazao-ya-maji',
                'name' => 'Uvuvi & Mazao ya Maji',
                'short_name' => 'Uvuvi',
                'category' => 'Uvuvi',
                'description' => 'Jadili ufugaji wa samaki, uvuvi endelevu na biashara ya mazao ya maji.',
                'image_url' => 'https://images.unsplash.com/photo-1518837695005-2083093ee35b?auto=format&fit=crop&w=240&q=80',
                'sort_order' => 3,
            ],
            [
                'slug' => 'mbogamboga-matunda',
                'name' => 'Mbogamboga & Matunda (Horticulture)',
                'short_name' => 'Bustani',
                'category' => 'Kilimo',
                'description' => 'Pata na shiriki maarifa ya mbogamboga, matunda na kilimo cha bustani.',
                'image_url' => 'https://images.unsplash.com/photo-1560493676-04071c5f467b?auto=format&fit=crop&w=240&q=80',
                'sort_order' => 4,
            ],
            [
                'slug' => 'alizeti-mbegu-mafuta',
                'name' => 'Kilimo cha Alizeti & Mbegu za Mafuta',
                'short_name' => 'Alizeti',
                'category' => 'Kilimo',
                'description' => 'Jadili uzalishaji, uchakataji na masoko ya alizeti na mbegu za mafuta.',
                'image_url' => 'https://images.unsplash.com/photo-1500937386664-56d1dfef3854?auto=format&fit=crop&w=240&q=80',
                'sort_order' => 5,
            ],
            [
                'slug' => 'soko-pembejeo-mbolea',
                'name' => 'Soko la Pembejeo & Mbolea',
                'short_name' => 'Pembejeo',
                'category' => 'Biashara',
                'description' => 'Linganisha taarifa za pembejeo, mbolea, upatikanaji na matumizi sahihi.',
                'image_url' => 'https://images.unsplash.com/photo-1542838132-92c53300491e?auto=format&fit=crop&w=240&q=80',
                'sort_order' => 6,
            ],
            [
                'slug' => 'afya-mkulima-familia',
                'name' => 'Afya ya Mkulima & Familia',
                'short_name' => 'Afya',
                'category' => 'Afya',
                'description' => 'Shirikishana taarifa za afya na ustawi wa wakulima na familia zao.',
                'image_url' => 'https://images.unsplash.com/photo-1532938911079-1b06ac7ceec7?auto=format&fit=crop&w=240&q=80',
                'sort_order' => 7,
            ],
            [
                'slug' => 'mpira-michezo',
                'name' => 'Kijiwe cha Mpira & Michezo',
                'short_name' => 'Michezo',
                'category' => 'Michezo/Mipira',
                'description' => 'Pumzika, jadili michezo na ungana na jamii ya wakulima.',
                'image_url' => 'https://images.unsplash.com/photo-1461896836934-ffe607ba8211?auto=format&fit=crop&w=240&q=80',
                'sort_order' => 8,
            ],
            [
                'slug' => 'hali-ya-hewa-tabianchi',
                'name' => 'Hali ya Hewa & Mabadiliko ya Tabianchi',
                'short_name' => 'Hali ya Hewa',
                'category' => 'Mazingira',
                'description' => 'Jadili utabiri wa hali ya hewa, athari za tabianchi na kilimo himilivu.',
                'image_url' => 'https://images.unsplash.com/photo-1470071459604-3b5ec3a7fe05?auto=format&fit=crop&w=240&q=80',
                'sort_order' => 9,
            ],
            [
                'slug' => 'ujasiriamali-mikopo-kilimo',
                'name' => 'Ujasiriamali & Mikopo ya Kilimo',
                'short_name' => 'Ujasiriamali',
                'category' => 'Biashara',
                'description' => 'Shirikishana mawazo ya biashara, uwekezaji na ufadhili wa kilimo.',
                'image_url' => 'https://images.unsplash.com/photo-1454165804606-c3d57bc86b40?auto=format&fit=crop&w=240&q=80',
                'sort_order' => 10,
            ],
        ];

        $rows = array_map(fn (array $community) => [
            ...$community,
            'is_private' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ], $communities);

        DB::table('kijiwe_communities')->upsert(
            $rows,
            ['slug'],
            ['name', 'short_name', 'category', 'description', 'image_url', 'is_private', 'sort_order', 'updated_at']
        );
    }
}
