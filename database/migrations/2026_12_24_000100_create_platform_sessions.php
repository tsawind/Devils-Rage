<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 24 Dec (Tsa: "Show me better logs of who is on what platform for how long", admin only): one
 * row per stretch of time someone had the map open, in the app or a browser.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80)->nullable();
            $table->string('platform', 16);
            $table->string('app_version', 40)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('last_seen_at');
            $table->index(['user_id', 'last_seen_at']);
            $table->index('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_sessions');
    }
};
