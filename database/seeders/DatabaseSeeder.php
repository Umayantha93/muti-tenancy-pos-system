<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            FeatureSeeder::class,
            TenantUserSeeder::class,
            SajeeAutoScanningSeeder::class,
            SunshineAutoSpaSeeder::class,
            AjithMobileAndVideoSeeder::class,
            BobbyLankaAutoMartSeeder::class,
            RusiruMotorsSeeder::class,
            CasualClubSeeder::class,
            MrPaintSeeder::class,
            CoolAirServicesSeeder::class,
            ClearViewCctvSeeder::class,
            GlobalClientSeeder::class,
            CeylonHaulSeeder::class,
            IslandFreightSeeder::class,
        ]);
    }
}
