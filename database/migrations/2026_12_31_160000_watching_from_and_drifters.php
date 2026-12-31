<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 31 Dec: where a camera watches from (its character leaving that system turns its watch off),
 * and drifters seen in a system.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('map_cameras', function (Blueprint $table): void {
            $table->unsignedBigInteger('watching_from_id')->nullable();
            $table->timestamp('left_at')->nullable();
        });
        Schema::table('map_solarsystems', function (Blueprint $table): void {
            $table->unsignedTinyInteger('drifters')->nullable();
            $table->timestamp('drifters_at')->nullable();
            $table->timestamp('drifters_missed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('map_cameras', fn (Blueprint $table) => $table->dropColumn(['watching_from_id', 'left_at']));
        Schema::table('map_solarsystems', fn (Blueprint $table) => $table->dropColumn(['drifters', 'drifters_at', 'drifters_missed_at']));
    }
};
