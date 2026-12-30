<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * 30 Dec: fits that may come from another ship of the same type: read without knowing which ship
     * it was, or since this morning's update (13:00 UTC). They're read again from the exact ship.
     */
    public function up(): void
    {
        DB::table('ship_profiles')->where('source', 'seat')
            ->where(fn ($query) => $query->whereNull('ship_item_id')->orWhere('fitted_at', '>=', '2026-12-30 12:55:00'))
            ->delete();
    }

    public function down(): void {}
};
