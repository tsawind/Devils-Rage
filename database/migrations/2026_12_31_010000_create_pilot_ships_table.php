<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 31 Dec: what each pilot was last seen flying, counted from the kills that come in: the Local
     * scanner looks strangers up here instead of reading through every kill.
     */
    public function up(): void
    {
        Schema::create('pilot_ships', function (Blueprint $table): void {
            $table->unsignedBigInteger('character_id');
            $table->unsignedInteger('ship_type_id');
            $table->unsignedInteger('kills')->default(0);
            $table->unsignedInteger('losses')->default(0);
            $table->unsignedInteger('last_solarsystem_id');
            $table->timestamp('last_at');
            $table->primary(['character_id', 'ship_type_id']);
            $table->index('last_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pilot_ships');
    }
};
