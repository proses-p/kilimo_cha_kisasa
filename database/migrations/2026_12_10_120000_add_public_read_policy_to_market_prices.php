<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $policyExists = DB::table('pg_policies')
            ->where('schemaname', 'public')
            ->where('tablename', 'market_prices')
            ->where('policyname', 'market_prices_public_select')
            ->exists();

        if (!$policyExists) {
            DB::statement(
                'CREATE POLICY market_prices_public_select ON public.market_prices FOR SELECT TO anon USING (true)'
            );
        }
    }

    public function down(): void
    {
        DB::statement('DROP POLICY IF EXISTS market_prices_public_select ON public.market_prices');
    }
};
