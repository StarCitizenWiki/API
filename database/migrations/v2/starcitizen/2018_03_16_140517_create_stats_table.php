<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'stats',
            static function (Blueprint $table) {
                $table->id();
                $table->decimal('funds', 15, 2)->unsigned();
                $table->unsignedBigInteger('fleet');
                $table->unsignedBigInteger('fans');
                $table->timestamps();
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('stats');
    }
};
