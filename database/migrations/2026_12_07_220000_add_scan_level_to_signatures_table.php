<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 7 Dec (Tsa): a signature's "Scanning difficulty: Level I–V", as the probe scanner's map
     * shows it while it's being scanned. A static and a wandering hole of the same type can
     * differ (Daisy's V753 static is Level I, a wandering V753 was Level II).
     */
    public function up(): void
    {
        Schema::table('signatures', function (Blueprint $table): void {
            $table->unsignedTinyInteger('scan_level')->nullable()->after('is_wandering');
        });
    }

    public function down(): void
    {
        Schema::table('signatures', function (Blueprint $table): void {
            $table->dropColumn('scan_level');
        });
    }
};
