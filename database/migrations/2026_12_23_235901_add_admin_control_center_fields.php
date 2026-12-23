<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'region')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('region', 120)->nullable();
            });
        }

        if (! Schema::hasColumn('kijiwe_communities', 'entry_fee_tzs')) {
            Schema::table('kijiwe_communities', function (Blueprint $table) {
                $table->unsignedBigInteger('entry_fee_tzs')->default(0);
            });
        }

        if (! Schema::hasColumn('kijiwe_expert_profiles', 'bio')) {
            Schema::table('kijiwe_expert_profiles', function (Blueprint $table) {
                $table->text('bio')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('kijiwe_expert_profiles', 'bio')) {
            Schema::table('kijiwe_expert_profiles', function (Blueprint $table) {
                $table->dropColumn('bio');
            });
        }

        if (Schema::hasColumn('kijiwe_communities', 'entry_fee_tzs')) {
            Schema::table('kijiwe_communities', function (Blueprint $table) {
                $table->dropColumn('entry_fee_tzs');
            });
        }

        if (Schema::hasColumn('users', 'region')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('region');
            });
        }
    }
};
