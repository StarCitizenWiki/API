<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_item_data', static function (Blueprint $table) {
            $table->dropIndex(['item_id', 'game_version_id']);

            $table->dropIndex(['game_version_id']);

            $table->dropIndex(['classification']);

            $table->dropIndex(['type', 'sub_type']);

            $table->dropIndex(['manufacturer_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::table('game_item_data', static function (Blueprint $table) {
            $table->index(['item_id', 'game_version_id']);
            $table->index(['game_version_id']);
            $table->index(['classification']);
            $table->index(['type', 'sub_type']);
            $table->index(['manufacturer_id', 'type']);
        });
    }
};
