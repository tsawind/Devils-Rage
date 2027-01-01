<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 31 Dec: a pilot its owner marked as too valuable to light a cyno ("worth way more than the Panther").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('characters', fn (Blueprint $table) => $table->boolean('keep_safe')->default(false));
    }

    public function down(): void
    {
        Schema::table('characters', fn (Blueprint $table) => $table->dropColumn('keep_safe'));
    }
};
