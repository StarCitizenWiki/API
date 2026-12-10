<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Game\Manufacturer;
use Database\Seeders\Rsi\CommLink\CategoryTableSeeder;
use Database\Seeders\Rsi\CommLink\ChannelTableSeeder;
use Database\Seeders\Rsi\CommLink\SeriesTableSeeder;
use Database\Seeders\StarCitizen\ProductionNoteTableSeeder;
use Database\Seeders\StarCitizen\ProductionStatusTableSeeder;
use Database\Seeders\StarCitizen\Vehicle\SizeTableSeeder;
use Database\Seeders\StarCitizen\Vehicle\TypeTableSeeder;
use Database\Seeders\System\LanguageTableSeeder;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * @return void
     */
    public function run()
    {
        $this->seedSystemTables();
        $this->seedApiTables();
        $this->seedRsiTables();

        Manufacturer::query()->updateOrCreate([
            'uuid' => '00000000-0000-0000-0000-000000000000',
        ], [
            'name' => 'Unknown Manufacturer',
            'code' => 'UNKN',
        ]);
    }

    private function seedSystemTables()
    {
        $this->call(LanguageTableSeeder::class);
    }

    private function seedApiTables()
    {

        $this->call(ProductionStatusTableSeeder::class);
        $this->call(ProductionNoteTableSeeder::class);

        $this->call(SizeTableSeeder::class);
        $this->call(TypeTableSeeder::class);
    }

    private function seedRsiTables()
    {
        $this->call(CategoryTableSeeder::class);
        $this->call(ChannelTableSeeder::class);
        $this->call(SeriesTableSeeder::class);
    }
}
