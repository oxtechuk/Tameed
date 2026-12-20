<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row: the module settings (versions, maintenance, login, home layout).
        Schema::create('ma_settings', function (Blueprint $table) {
            $table->id();
            $table->json('data')->nullable();
            $table->timestamps();
        });

        // A customer registered in the app (phone + one-time code).
        Schema::create('ma_customers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150)->nullable();
            $table->string('phone', 20)->unique();
            $table->string('email', 150)->nullable();
            $table->string('locale', 5)->default('ar');
            $table->string('status', 20)->default('active')->index();
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamps();

            $table->index('created_at');
        });

        // An app install (one per phone), registered customer or not.
        Schema::create('ma_devices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('customer_id')->nullable()->constrained('ma_customers')->nullOnDelete();
            $table->string('platform', 10)->nullable()->index();
            $table->string('os_version', 30)->nullable();
            $table->string('app_version', 30)->nullable();
            $table->string('model', 80)->nullable();
            $table->string('locale', 5)->nullable();
            $table->string('push_token', 255)->nullable();
            $table->unsignedInteger('sessions_count')->default(0);
            $table->timestamp('first_seen_at')->nullable()->index();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamps();
        });

        // An app session: ends after 30 minutes in the background.
        Schema::create('ma_sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('device_id')->constrained('ma_devices')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('ma_customers')->nullOnDelete();
            $table->string('platform', 10)->nullable();
            $table->string('app_version', 30)->nullable();
            $table->unsignedInteger('screens')->default(0);
            $table->unsignedInteger('events_count')->default(0);
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->timestamp('started_at')->index();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();

            $table->index(['device_id', 'started_at']);
        });

        Schema::create('ma_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained('ma_devices')->cascadeOnDelete();
            $table->foreignId('session_id')->nullable()->constrained('ma_sessions')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('ma_customers')->nullOnDelete();
            $table->string('type', 40);
            $table->string('name', 150)->nullable();
            $table->string('screen', 100)->nullable();
            $table->unsignedBigInteger('car_id')->nullable();
            $table->unsignedBigInteger('banner_id')->nullable();
            $table->json('properties')->nullable();
            $table->timestamp('created_at')->index();

            $table->index(['type', 'created_at']);
            $table->index(['customer_id', 'id']);
            $table->index(['device_id', 'id']);
        });

        // Sliders and banners shown in the app (images + where a tap goes).
        Schema::create('ma_banners', function (Blueprint $table) {
            $table->id();
            $table->string('type', 10)->default('banner');
            $table->string('placement', 30)->default('home');
            $table->json('title')->nullable();
            $table->json('subtitle')->nullable();
            $table->string('image');
            $table->string('image_en')->nullable();
            $table->string('action_type', 20)->default('none');
            $table->string('action_value', 500)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('views_count')->default(0);
            $table->unsignedInteger('clicks_count')->default(0);
            $table->timestamps();

            $table->index(['type', 'placement', 'is_active', 'sort_order']);
        });

        // Cars picked by the admin for the app's home sections (featured, new arrivals, ...).
        Schema::create('ma_featured_cars', function (Blueprint $table) {
            $table->id();
            $table->string('section', 30);
            $table->foreignId('car_id')->constrained('cars')->cascadeOnDelete();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['section', 'car_id']);
            $table->index(['section', 'sort_order']);
        });

        Schema::create('ma_favorites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('ma_customers')->cascadeOnDelete();
            $table->foreignId('car_id')->constrained('cars')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['customer_id', 'car_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ma_favorites');
        Schema::dropIfExists('ma_featured_cars');
        Schema::dropIfExists('ma_banners');
        Schema::dropIfExists('ma_events');
        Schema::dropIfExists('ma_sessions');
        Schema::dropIfExists('ma_devices');
        Schema::dropIfExists('ma_customers');
        Schema::dropIfExists('ma_settings');
    }
};
