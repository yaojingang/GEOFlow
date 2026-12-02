<?php

namespace Database\Seeders;

use App\Services\CitySubsites\ChinaRegionImportService;
use Illuminate\Database\Seeder;

class ChinaRegionSeeder extends Seeder
{
    public function run(ChinaRegionImportService $importer): void
    {
        $importer->import();
    }
}
