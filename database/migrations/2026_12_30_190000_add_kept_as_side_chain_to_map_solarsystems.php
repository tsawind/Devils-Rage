<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** 30 Dec: "Disconnect (keep as side chain)": an old chain that stays until someone clears it. */
    public function up(): void
    {
        Schema::table('map_solarsystems', function (Blueprint $table): void {
            $table->boolean('kept_as_side_chain')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('map_solarsystems', function (Blueprint $table): void {
            $table->dropColumn('kept_as_side_chain');
        });
    }
};
