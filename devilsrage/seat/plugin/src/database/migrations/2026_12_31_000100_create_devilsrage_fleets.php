<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 31 Dec: several saved fleets instead of one: the corp's (no owner; leaders change them) and
     * each pilot's own. Whoever saved "my fleet" on Fleet readiness finds it here.
     */
    public function up(): void
    {
        if (! Schema::hasTable('devilsrage_fleets')) {
            Schema::create('devilsrage_fleets', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable()->index('dr_fleets_user');
                $table->string('name', 80);
                $table->string('notes', 1000)->nullable();
                $table->text('ships');
                $table->unsignedInteger('position')->default(0);
                $table->timestamps();
            });
        }
        foreach (DB::table('devilsrage_settings')->where('key', 'like', 'fleet_ready_%')->get(['key', 'value']) as $row) {
            $userId = (int) substr((string) $row->key, strlen('fleet_ready_'));
            $lines = json_decode((string) $row->value, true);
            if ($userId === 0 || ! is_array($lines) || $lines === [] || DB::table('devilsrage_fleets')->where('user_id', $userId)->exists()) {
                continue;
            }
            $ships = [];
            foreach ($lines as $fit => $count) {
                $ships[] = ['fit' => (int) $fit, 'hull' => null, 'count' => (int) $count];
            }
            DB::table('devilsrage_fleets')->insert(['user_id' => $userId, 'name' => 'My fleet', 'ships' => json_encode($ships), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('devilsrage_fleets');
    }
};
