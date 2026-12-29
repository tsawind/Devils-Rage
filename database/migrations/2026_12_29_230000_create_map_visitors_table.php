<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 29 Dec: ships in our holes that aren't ours, and where they were seen; and since when a
     * camera has been on the hole it watches now.
     */
    public function up(): void
    {
        Schema::create('map_visitors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('map_id')->constrained()->cascadeOnDelete();
            $table->string('ship_name', 120)->default('');
            $table->string('ship_type', 80);
            $table->string('pilot_name', 80)->nullable();
            $table->unsignedBigInteger('pilot_id')->nullable();
            $table->boolean('ours')->default(false);
            $table->unsignedInteger('last_solarsystem_id');
            $table->json('sightings');
            $table->timestamp('last_seen_at');
            $table->timestamps();
            $table->index(['map_id', 'last_seen_at']);
            $table->index(['map_id', 'ship_type']);
        });
        Schema::table('map_cameras', function (Blueprint $table): void {
            $table->timestamp('pinned_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('map_cameras', function (Blueprint $table): void {
            $table->dropColumn('pinned_at');
        });
        Schema::dropIfExists('map_visitors');
    }
};
