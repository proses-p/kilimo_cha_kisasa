
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forum_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('author_name');
            $table->text('author_role');
            $table->boolean('is_verified_agronomist')->default(false);
            $table->text('channel');
            $table->text('region');
            $table->text('title');
            $table->text('content');
            $table->text('image_url')->nullable();
            $table->integer('likes_count')->default(0);
            $table->integer('replies_count')->default(0);
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['channel', 'created_at'], 'forum_posts_channel_created_idx');
            $table->index(['region', 'created_at'], 'forum_posts_region_created_idx');
        });

        Schema::create('agronomist_consultations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('farmer_id')->constrained('users')->cascadeOnDelete();
            $table->text('farmer_name');
            $table->text('farmer_phone');
            $table->text('agronomist_name')->default('Bwana Shamba');
            $table->text('topic');
            $table->timestampTz('preferred_date');
            $table->text('status')->default('pending');
            $table->timestampTz('created_at')->useCurrent();

            $table->index(
                ['farmer_id', 'preferred_date'],
                'agronomist_consultations_farmer_date_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agronomist_consultations');
        Schema::dropIfExists('forum_posts');
    }
};
