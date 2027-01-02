<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** 1 Jan: when the desktop app last saw this pilot's EVE client open. */
    public function up(): void
    {
        Schema::table('character_statuses', function (Blueprint $table): void {
            $table->timestamp('app_seen_at')->nullable()->after('app_location_at');
        });
    }

    public function down(): void
    {
        Schema::table('character_statuses', function (Blueprint $table): void {
            $table->dropColumn('app_seen_at');
        });
    }
};
