<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row: the module settings (banner texts, consent mode, retention).
        Schema::create('vt_settings', function (Blueprint $table) {
            $table->id();
            $table->json('data')->nullable();
            $table->timestamps();
        });

        // A browser, identified by the first-party "sk_vid" cookie (set only with analytics consent).
        Schema::create('vt_visitors', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $table->boolean('consent_analytics')->default(false);
            $table->boolean('consent_marketing')->default(false);
            $table->timestamp('consent_at')->nullable();
            $table->string('first_channel', 100)->nullable();
            $table->string('first_utm_source', 150)->nullable();
            $table->string('first_utm_medium', 150)->nullable();
            $table->string('first_utm_campaign', 150)->nullable();
            $table->string('first_referrer', 500)->nullable();
            $table->string('landing_page', 500)->nullable();
            $table->string('last_channel', 100)->nullable();
            $table->string('device', 20)->nullable();
            $table->string('browser', 40)->nullable();
            $table->string('os', 40)->nullable();
            $table->string('country', 2)->nullable();
            $table->string('language', 10)->nullable();
            $table->string('name', 150)->nullable();
            $table->string('phone', 30)->nullable()->index();
            $table->string('email', 150)->nullable();
            $table->unsignedInteger('sessions_count')->default(0);
            $table->unsignedInteger('pageviews_count')->default(0);
            $table->unsignedInteger('events_count')->default(0);
            $table->timestamp('first_seen_at')->nullable()->index();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamps();
        });

        // A visit: ends after 30 minutes without activity.
        Schema::create('vt_sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('visitor_id')->constrained('vt_visitors')->cascadeOnDelete();
            $table->string('channel', 100)->nullable()->index();
            $table->string('utm_source', 150)->nullable();
            $table->string('utm_medium', 150)->nullable();
            $table->string('utm_campaign', 150)->nullable();
            $table->string('referrer', 500)->nullable();
            $table->string('landing_page', 500)->nullable();
            $table->string('exit_page', 500)->nullable();
            $table->string('device', 20)->nullable();
            $table->unsignedInteger('pageviews')->default(0);
            $table->unsignedInteger('events_count')->default(0);
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->timestamp('started_at')->index();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();

            $table->index(['visitor_id', 'started_at']);
        });

        Schema::create('vt_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visitor_id')->constrained('vt_visitors')->cascadeOnDelete();
            $table->foreignId('session_id')->nullable()->constrained('vt_sessions')->cascadeOnDelete();
            $table->string('type', 40);
            $table->string('name', 150)->nullable();
            $table->string('path', 500)->nullable();
            $table->string('title', 255)->nullable();
            $table->json('properties')->nullable();
            $table->timestamp('created_at')->index();

            $table->index(['visitor_id', 'id']);
            $table->index(['type', 'created_at']);
        });

        // Proof of every consent decision (PDPL): what was chosen, under which policy version, when.
        Schema::create('vt_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visitor_id')->nullable()->constrained('vt_visitors')->nullOnDelete();
            $table->string('action', 20);
            $table->boolean('analytics')->default(false);
            $table->boolean('marketing')->default(false);
            $table->string('policy_version', 20)->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vt_consents');
        Schema::dropIfExists('vt_events');
        Schema::dropIfExists('vt_sessions');
        Schema::dropIfExists('vt_visitors');
        Schema::dropIfExists('vt_settings');
    }
};
