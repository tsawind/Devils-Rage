<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 28 Dec: a structure's own number in EVE (from its chat link), which survives renames and
 * transfers and tells about when it was put up; and which corporations / alliances are a bigger
 * group's farm (Lazerhawks, Hard Knocks, ...), per map.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intel_structures', function (Blueprint $table): void {
            $table->unsignedBigInteger('eve_id')->nullable()->after('kind');
            $table->index(['map_id', 'eve_id']);
        });

        Schema::create('intel_group_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('map_id')->constrained()->cascadeOnDelete();
            $table->string('group_name', 80);
            $table->string('member_name', 120);
            $table->string('created_by_name', 120)->nullable();
            $table->timestamps();
            $table->unique(['map_id', 'member_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intel_group_members');
        Schema::table('intel_structures', function (Blueprint $table): void {
            $table->dropIndex(['map_id', 'eve_id']);
            $table->dropColumn('eve_id');
        });
    }
};
