<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('forum_posts') || !Schema::hasTable('agronomist_consultations')) {
            throw new RuntimeException(
                'Apply the existing Kijiwe schema before creating Kijiwe communities.'
            );
        }

        Schema::create('kijiwe_communities', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 120)->unique();
            $table->string('name', 180);
            $table->string('short_name', 80);
            $table->string('category', 80);
            $table->text('description');
            $table->text('image_url')->nullable();
            $table->boolean('is_private')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['is_private', 'sort_order']);
        });

        Schema::create('kijiwe_community_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('community_id')->constrained('kijiwe_communities')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('joined_at');
            $table->timestamps();
            $table->unique(['community_id', 'user_id'], 'kijiwe_community_member_unique');
        });

        Schema::create('kijiwe_expert_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('specialty', 120)->nullable();
            $table->string('availability_status', 30)->nullable();
            $table->timestamps();
        });

        Schema::create('forum_post_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('forum_posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('created_at');
            $table->unique(['post_id', 'user_id'], 'forum_post_view_user_unique');
        });

        Schema::table('forum_posts', function (Blueprint $table) {
            $table->foreignId('community_id')->nullable()->constrained('kijiwe_communities')->nullOnDelete();
            $table->index(['community_id', 'created_at'], 'forum_posts_community_created_idx');
        });

        Schema::table('agronomist_consultations', function (Blueprint $table) {
            $table->foreignId('agronomist_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('agronomist_consultations', function (Blueprint $table) {
            $table->dropForeign(['agronomist_id']);
            $table->dropColumn('agronomist_id');
        });

        Schema::table('forum_posts', function (Blueprint $table) {
            $table->dropIndex('forum_posts_community_created_idx');
            $table->dropForeign(['community_id']);
            $table->dropColumn('community_id');
        });

        Schema::dropIfExists('forum_post_views');
        Schema::dropIfExists('kijiwe_expert_profiles');
        Schema::dropIfExists('kijiwe_community_memberships');
        Schema::dropIfExists('kijiwe_communities');
    }
};
