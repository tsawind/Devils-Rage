<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 30 Dec: the static that collapsed is taken off the map at once; its name and hole type wait
     * here for the new one.
     */
    public function up(): void
    {
        Schema::table('maps', function (Blueprint $table): void {
            $table->json('rage_roll_old_static')->nullable()->after('rage_roll_collapsed_by');
        });
    }

    public function down(): void
    {
        Schema::table('maps', function (Blueprint $table): void {
            $table->dropColumn('rage_roll_old_static');
        });
    }
};
