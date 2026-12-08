<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 7 Dec (Tsa: "use the app to access and do the stuff for SeAT"): each Devils app gets a key
     * of its own (only its hash is kept; revocable), and a private place for its files (save files
     * to carry to another PC; setups shared with the corp only when shared).
     */
    public function up(): void
    {
        if (! Schema::hasTable('devilsrage_app_keys')) {
            Schema::create('devilsrage_app_keys', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->index('dr_app_keys_user');
                $table->string('name', 80);
                $table->char('key_hash', 64)->unique('dr_app_keys_hash');
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('devilsrage_app_files')) {
            Schema::create('devilsrage_app_files', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->index('dr_app_files_user');
                $table->string('kind', 20);
                $table->string('name', 120);
                $table->unsignedBigInteger('bytes')->default(0);
                $table->unsignedBigInteger('expected')->default(0);
                $table->boolean('shared')->default(false);
                $table->boolean('ready')->default(false);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('devilsrage_app_files');
        Schema::dropIfExists('devilsrage_app_keys');
    }
};
