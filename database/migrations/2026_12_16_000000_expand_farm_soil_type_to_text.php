<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE farms DROP CONSTRAINT IF EXISTS farms_soil_type_check');
        DB::statement('ALTER TABLE farms ALTER COLUMN soil_type TYPE varchar(255) USING soil_type::text');
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            UPDATE farms
            SET soil_type = CASE
                WHEN lower(soil_type) LIKE '%loam%' OR lower(soil_type) LIKE '%tifutifu laini%' THEN 'loamy'
                WHEN lower(soil_type) LIKE '%clay%' OR lower(soil_type) LIKE '%tifutifu%' THEN 'clay'
                WHEN lower(soil_type) LIKE '%sand%' OR lower(soil_type) LIKE '%mchanga%' THEN 'sandy'
                WHEN lower(soil_type) LIKE '%silt%' OR lower(soil_type) LIKE '%matope%' THEN 'silty'
                WHEN lower(soil_type) LIKE '%peat%' OR lower(soil_type) LIKE '%mboji%' THEN 'peaty'
                ELSE 'loamy'
            END
        SQL);
        DB::statement("ALTER TABLE farms ADD CONSTRAINT farms_soil_type_check CHECK (soil_type IN ('clay', 'sandy', 'loamy', 'silty', 'peaty'))");
    }
};
