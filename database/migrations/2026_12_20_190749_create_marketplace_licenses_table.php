<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Licenses issued by the base project (module marketplace) to client projects.
     * Only the base project uses this table; on client projects it stays empty.
     */
    public function up(): void
    {
        if (Schema::hasTable('marketplace_licenses')) {
            return;
        }

        Schema::create('marketplace_licenses', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('key_hash', 64)->unique();
            $table->string('key_prefix', 16)->index();
            $table->string('domain', 191)->nullable();
            $table->string('edition', 20)->default('standard');
            $table->json('modules')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_licenses');
    }
};
