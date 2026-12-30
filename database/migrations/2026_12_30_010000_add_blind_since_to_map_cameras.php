<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** 30 Dec: since when a camera's hole hasn't been in its picture. */
    public function up(): void
    {
        Schema::table('map_cameras', function (Blueprint $table): void {
            $table->timestamp('blind_since')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('map_cameras', function (Blueprint $table): void {
            $table->dropColumn('blind_since');
        });
    }
};
