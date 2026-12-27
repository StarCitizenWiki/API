<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comm_links', static function (Blueprint $table): void {
            $table->text('raw_title')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('comm_links', static function (Blueprint $table): void {
            $table->dropColumn('raw_title');
        });
    }
};
