<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('buyer_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('business_name', 180);
            $table->string('registration_number', 100)->nullable();
            $table->string('contact_person', 150);
            $table->string('business_category', 100);
            $table->string('region', 120);
            $table->string('district', 120);
            $table->string('address', 255)->nullable();
            $table->string('phone', 30);
            $table->string('email', 150)->nullable();
            $table->text('commodities')->nullable();
            $table->string('verification_status', 30)->default('pending_verification');
            $table->text('verification_notes')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('buyer_verification_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('buyer_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->cascadeOnDelete();
            $table->string('document_type', 80);
            $table->string('title', 180);
            $table->string('file_path', 255);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('file_size');
            $table->timestamps();
        });

        Schema::create('harvest_contributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cooperative_id')->constrained()->cascadeOnDelete();
            $table->foreignId('farmer_id')->constrained('users')->cascadeOnDelete();
            $table->string('product', 120);
            $table->string('variety', 120)->nullable();
            $table->decimal('quantity', 16, 3);
            $table->string('unit', 20);
            $table->decimal('bag_weight_kg', 12, 3)->nullable();
            $table->decimal('verified_quantity', 16, 3)->nullable();
            $table->string('quality', 60)->nullable();
            $table->date('harvest_date');
            $table->string('harvest_location', 255)->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 30)->default('submitted');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('verification_notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['cooperative_id', 'product', 'status']);
        });

        Schema::create('harvest_contribution_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contribution_id')->constrained('harvest_contributions')->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->decimal('quantity_before', 16, 3)->nullable();
            $table->decimal('quantity_after', 16, 3)->nullable();
            $table->decimal('verified_quantity_before', 16, 3)->nullable();
            $table->decimal('verified_quantity_after', 16, 3)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('cooperative_inventories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cooperative_id')->constrained()->cascadeOnDelete();
            $table->string('product', 120);
            $table->string('variety', 120)->nullable();
            $table->string('unit', 20);
            $table->string('quality', 60)->default('unclassified');
            $table->decimal('contributed_quantity', 16, 3)->default(0);
            $table->decimal('verified_quantity', 16, 3)->default(0);
            $table->decimal('available_quantity', 16, 3)->default(0);
            $table->decimal('reserved_quantity', 16, 3)->default(0);
            $table->decimal('sold_quantity', 16, 3)->default(0);
            $table->timestamps();
            $table->unique(['cooperative_id', 'product', 'variety', 'unit', 'quality'], 'cooperative_inventory_unique');
        });

        Schema::create('inventory_ledgers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_id')->constrained('cooperative_inventories')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('contribution_id')->nullable()->constrained('harvest_contributions')->nullOnDelete();
            $table->string('entry_type', 50);
            $table->decimal('quantity_change', 16, 3);
            $table->decimal('available_before', 16, 3);
            $table->decimal('available_after', 16, 3);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('cooperative_marketplace_listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cooperative_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inventory_id')->constrained('cooperative_inventories')->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->string('title', 180);
            $table->string('product', 120);
            $table->string('variety', 120)->nullable();
            $table->decimal('quantity', 16, 3);
            $table->string('unit', 20);
            $table->string('quality', 60);
            $table->date('harvest_period_start')->nullable();
            $table->date('harvest_period_end')->nullable();
            $table->decimal('asking_price', 16, 2);
            $table->char('currency', 3)->default('TZS');
            $table->string('price_unit', 20)->default('kg');
            $table->string('region', 120);
            $table->string('district', 120);
            $table->text('delivery_options')->nullable();
            $table->text('description')->nullable();
            $table->string('status', 30)->default('draft');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['status', 'product', 'region', 'district']);
        });

        Schema::create('buyer_purchase_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('buyer_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('listing_id')->nullable()->constrained('cooperative_marketplace_listings')->nullOnDelete();
            $table->foreignId('cooperative_id')->nullable()->constrained()->nullOnDelete();
            $table->string('product', 120);
            $table->decimal('requested_quantity', 16, 3);
            $table->string('unit', 20);
            $table->string('quality', 60)->nullable();
            $table->decimal('proposed_price', 16, 2);
            $table->char('currency', 3)->default('TZS');
            $table->string('delivery_location', 255);
            $table->date('preferred_delivery_date')->nullable();
            $table->text('requirements')->nullable();
            $table->decimal('counter_quantity', 16, 3)->nullable();
            $table->decimal('counter_price', 16, 2)->nullable();
            $table->string('status', 40)->default('request_submitted');
            $table->text('status_notes')->nullable();
            $table->timestamps();
            $table->index(['status', 'listing_id', 'cooperative_id']);
        });

        Schema::create('purchase_request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_request_id')->constrained('buyer_purchase_requests')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('from_status', 40)->nullable();
            $table->string('to_status', 40);
            $table->decimal('quantity', 16, 3)->nullable();
            $table->decimal('price', 16, 2)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('marketplace_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_request_id')->unique()->constrained('buyer_purchase_requests')->cascadeOnDelete();
            $table->foreignId('listing_id')->constrained('cooperative_marketplace_listings')->restrictOnDelete();
            $table->foreignId('cooperative_id')->constrained()->restrictOnDelete();
            $table->foreignId('buyer_profile_id')->constrained()->restrictOnDelete();
            $table->decimal('agreed_quantity', 16, 3);
            $table->string('unit', 20);
            $table->decimal('agreed_price', 16, 2);
            $table->char('currency', 3)->default('TZS');
            $table->decimal('gross_amount', 18, 2);
            $table->decimal('transport_cost', 18, 2)->default(0);
            $table->decimal('other_expenses', 18, 2)->default(0);
            $table->decimal('cooperative_deduction', 18, 2)->default(0);
            $table->decimal('distributable_amount', 18, 2)->default(0);
            $table->string('status', 40)->default('confirmed');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'cooperative_id', 'buyer_profile_id']);
        });

        Schema::create('transaction_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained('marketplace_transactions')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('from_status', 40)->nullable();
            $table->string('to_status', 40);
            $table->text('notes')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('logistics_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained('marketplace_transactions')->cascadeOnDelete();
            $table->string('provider_name', 180)->nullable();
            $table->string('vehicle_details', 255)->nullable();
            $table->string('pickup_location', 255);
            $table->string('delivery_location', 255);
            $table->decimal('estimated_cost', 18, 2)->nullable();
            $table->date('expected_delivery_date')->nullable();
            $table->string('status', 40)->default('awaiting_collection');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('delivery_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assignment_id')->constrained('logistics_assignments')->cascadeOnDelete();
            $table->foreignId('confirmed_by')->constrained('users')->cascadeOnDelete();
            $table->decimal('delivered_quantity', 16, 3);
            $table->decimal('accepted_quantity', 16, 3);
            $table->decimal('rejected_quantity', 16, 3)->default(0);
            $table->string('proof_path', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('confirmed_at');
            $table->timestamps();
        });

        Schema::create('payment_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained('marketplace_transactions')->cascadeOnDelete();
            $table->decimal('amount', 18, 2);
            $table->char('currency', 3)->default('TZS');
            $table->string('method', 60);
            $table->string('reference', 180)->nullable();
            $table->string('status', 40)->default('pending');
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('farmer_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained('marketplace_transactions')->cascadeOnDelete();
            $table->foreignId('farmer_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('verified_contribution', 16, 3);
            $table->decimal('contribution_percentage', 8, 5);
            $table->decimal('allocated_amount', 18, 2);
            $table->string('status', 40)->default('calculated');
            $table->string('payment_reference', 180)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['transaction_id', 'farmer_id']);
        });
    }

    public function down(): void
    {
        foreach ([
            'farmer_payouts', 'payment_records', 'delivery_confirmations',
            'logistics_assignments', 'transaction_events', 'marketplace_transactions',
            'purchase_request_events', 'buyer_purchase_requests',
            'cooperative_marketplace_listings', 'inventory_ledgers',
            'cooperative_inventories', 'harvest_contribution_audits',
            'harvest_contributions', 'buyer_verification_documents', 'buyer_profiles',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
