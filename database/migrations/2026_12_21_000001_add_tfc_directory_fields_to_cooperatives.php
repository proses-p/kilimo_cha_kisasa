<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $addRegistrationNumber = ! Schema::hasColumn('cooperatives', 'registration_number');
        $addCategory = ! Schema::hasColumn('cooperatives', 'category');
        $addMembersCount = ! Schema::hasColumn('cooperatives', 'members_count');
        $addEconomicActivities = ! Schema::hasColumn('cooperatives', 'economic_activities');
        $addSource = ! Schema::hasColumn('cooperatives', 'source');

        Schema::table('cooperatives', function (Blueprint $table) use (
            $addRegistrationNumber,
            $addCategory,
            $addMembersCount,
            $addEconomicActivities,
            $addSource
        ) {
            if ($addRegistrationNumber) {
                $table->string('registration_number', 100)->nullable()->unique();
            }
            if ($addCategory) {
                $table->string('category', 100)->nullable();
            }
            if ($addMembersCount) {
                $table->unsignedInteger('members_count')->default(0);
            }
            if ($addEconomicActivities) {
                $table->text('economic_activities')->nullable();
            }
            if ($addSource) {
                $table->string('source', 100)->nullable();
            }
        });

        if ($addCategory) {
            DB::table('cooperatives')->whereNull('category')->update(['category' => 'Other']);
            Schema::table('cooperatives', function (Blueprint $table) {
                $table->string('category', 100)->default('AMCOS')->change();
            });
        }

        if ($addSource) {
            DB::table('cooperatives')->whereNull('source')->update(['source' => 'Admin registration']);
            Schema::table('cooperatives', function (Blueprint $table) {
                $table->string('source', 100)->default('TFC Directory')->change();
            });
        }

        if (Schema::hasColumn('cooperative_rule_versions', 'created_by')) {
            Schema::table('cooperative_rule_versions', function (Blueprint $table) {
                $table->foreignId('created_by')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('cooperative_rule_versions', 'created_by')) {
            if (DB::table('cooperative_rule_versions')->whereNull('created_by')->exists()) {
                throw new RuntimeException(
                    'Cannot roll back: imported cooperative rules have no human creator.'
                );
            }
            Schema::table('cooperative_rule_versions', function (Blueprint $table) {
                $table->foreignId('created_by')->nullable(false)->change();
            });
        }

        $columns = array_values(array_filter(
            ['category', 'members_count', 'economic_activities', 'source'],
            fn ($column) => Schema::hasColumn('cooperatives', $column)
        ));

        if ($columns) {
            Schema::table('cooperatives', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
