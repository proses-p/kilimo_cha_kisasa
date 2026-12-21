<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'is_active')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_active')->default(true);
            });
        }

        if (!Schema::hasColumn('users', 'role')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('role', 30)->default('user');
            });
        }

        Schema::create('cooperatives', function (Blueprint $table) {
            $table->id();
            $table->string('name', 180);
            $table->text('description');
            $table->string('registration_number', 100)->nullable();
            $table->string('region', 120);
            $table->string('district', 120);
            $table->string('village', 160);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->json('primary_crops')->nullable();
            $table->string('chairperson_name', 150)->nullable();
            $table->string('chairperson_phone', 30)->nullable();
            $table->string('contact_email', 150)->nullable();
            $table->string('contact_phone', 30)->nullable();
            $table->text('proposed_membership_rules')->nullable();
            $table->string('verification_status', 30)->default('pending_verification');
            $table->text('verification_notes')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique('registration_number');
            $table->index(['verification_status', 'region', 'district', 'village']);
        });

        Schema::create('cooperative_verification_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cooperative_id')->constrained('cooperatives')->cascadeOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->cascadeOnDelete();
            $table->string('document_type', 80);
            $table->string('title', 180);
            $table->string('file_path', 255);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('file_size');
            $table->timestamps();
        });

        Schema::create('cooperative_rule_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cooperative_id')->constrained('cooperatives')->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('title', 180);
            $table->text('rules');
            $table->timestamp('effective_at')->nullable();
            $table->timestamps();
            $table->unique(['cooperative_id', 'version']);
        });

        Schema::create('cooperative_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cooperative_id')->constrained('cooperatives')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 30)->default('pending');
            $table->string('role', 30)->default('member');
            $table->timestamp('requested_at');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_notes')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->timestamps();
            $table->index(['cooperative_id', 'status']);
            $table->index(['user_id', 'status']);
        });

        DB::statement("
            CREATE UNIQUE INDEX cooperative_memberships_active_unique
            ON cooperative_memberships (cooperative_id, user_id)
            WHERE status IN ('pending', 'active')
        ");

        Schema::create('cooperative_rule_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('membership_id')->constrained('cooperative_memberships')->cascadeOnDelete();
            $table->foreignId('cooperative_rule_version_id')->constrained('cooperative_rule_versions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('accepted_at');
            $table->string('accepted_ip_hash', 64)->nullable();
            $table->timestamps();
            $table->unique(['membership_id', 'cooperative_rule_version_id'], 'cooperative_rule_acceptance_unique');
        });

        Schema::create('cooperative_officials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cooperative_id')->constrained('cooperatives')->cascadeOnDelete();
            $table->foreignId('membership_id')->constrained('cooperative_memberships')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 30);
            $table->string('status', 30)->default('active');
            $table->foreignId('appointed_by')->constrained('users')->cascadeOnDelete();
            $table->timestamp('appointed_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->unique(['cooperative_id', 'user_id', 'role'], 'cooperative_official_user_role_unique');
        });

        Schema::create('cooperative_verification_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cooperative_id')->constrained('cooperatives')->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->text('notes')->nullable();
            $table->timestamp('created_at');
            $table->index(['cooperative_id', 'created_at']);
        });

        Schema::create('cooperative_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 100);
            $table->string('entity_type', 100);
            $table->unsignedBigInteger('entity_id');
            $table->json('metadata')->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->timestamps();
            $table->index(['entity_type', 'entity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cooperative_audit_logs');
        Schema::dropIfExists('cooperative_verification_audits');
        Schema::dropIfExists('cooperative_officials');
        Schema::dropIfExists('cooperative_rule_acceptances');
        Schema::dropIfExists('cooperative_memberships');
        Schema::dropIfExists('cooperative_rule_versions');
        Schema::dropIfExists('cooperative_verification_documents');
        Schema::dropIfExists('cooperatives');
    }
};
