<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 18 Dec (Tsa: alerts for the Discord bot added and removed per row on the app's Assets page):
 * a watch can be for one system where you keep stuff (null = every system, the "/assets watch").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discord_asset_watches', function (Blueprint $table): void {
            $table->unsignedBigInteger('solarsystem_id')->nullable()->after('map_id');
            // The new key first: user_id's foreign key keeps an index while the old one goes.
            $table->unique(['user_id', 'map_id', 'solarsystem_id'], 'asset_watch_user_map_system_unique');
        });
        Schema::table('discord_asset_watches', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'map_id']);
        });
    }

    public function down(): void
    {
        Schema::table('discord_asset_watches', function (Blueprint $table): void {
            $table->unique(['user_id', 'map_id']);
        });
        Schema::table('discord_asset_watches', function (Blueprint $table): void {
            $table->dropUnique('asset_watch_user_map_system_unique');
            $table->dropColumn('solarsystem_id');
        });
    }
};
