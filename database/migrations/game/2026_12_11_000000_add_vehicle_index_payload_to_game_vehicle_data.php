<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_vehicle_data', static function (Blueprint $table): void {
            $table->jsonb('index_payload')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('game_vehicle_data', static function (Blueprint $table): void {
            $table->dropColumn('index_payload');
        });
    }
};
