<?php
// api/database/seeders/TatkalSeeder.php
//
// Run on a FRESH database (ids must start at 1):
//   php artisan migrate:fresh --seed --seeder=TatkalSeeder
//
// Default: 200 trains x 30 dates = 6,000 journeys x 1,296 berths = 7,776,000 seat rows.
// Smaller run while testing: add  SEED_TRAINS=20  to your .env  (20 trains = 777,600 seats)
// and remove it (or set 200) for the full run.
//
// Also creates 5,000 test users (user1@tatkal.test ... password "password")
// so the k6 load test can act as thousands of different people.
//
// Why raw DB::table()->insert in chunks and not Eloquent factories?
// Factories create one model object and one INSERT per row: 7.7 million round trips (hours).
// A chunk of 5,000 rows is ONE query: ~1,500 queries total (minutes).
// That is your first performance lesson, before any server is even running.

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class TatkalSeeder extends Seeder
{
    private const DAYS    = 30;
    private const COACHES = 18;
    private const BERTHS  = 72;
    private const CHUNK   = 5000;

    public function run(): void
    {
        DB::disableQueryLog();                         // otherwise Laravel keeps every query in memory
        $trains = (int) env('SEED_TRAINS', 200);

        // 0. Test users. Hash the password ONCE: bcrypt is slow by design (~50-100 ms),
        //    5,000 separate hashes would take minutes.
        $password = Hash::make('password');
        $now      = now();
        $rows     = [];
        for ($u = 1; $u <= 5000; $u++) {
            $rows[] = [
                'name'       => "User $u",
                'email'      => "user$u@tatkal.test",
                'password'   => $password,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('users')->insert($chunk);
        }
        $this->command->info('Users: 5000');

        // 1. Trains: 12001, 12002, ...
        $rows = [];
        for ($t = 1; $t <= $trains; $t++) {
            $rows[] = ['train_no' => (string) (12000 + $t), 'name' => "Express $t"];
        }
        DB::table('trains')->insert($rows);
        $this->command->info("Trains: $trains");

        // 2. Journeys: each train runs every day for the next 30 days.
        //    Journey 1 = train 12001 tomorrow = the HOT train everyone fights for.
        $start = now()->startOfDay()->addDay();
        $rows  = [];
        for ($t = 1; $t <= $trains; $t++) {
            for ($d = 0; $d < self::DAYS; $d++) {
                $date   = $start->copy()->addDays($d);
                $rows[] = [
                    'train_id'        => $t,
                    'journey_date'    => $date->toDateString(),
                    'tatkal_opens_at' => $date->copy()->subDay()->setTime(10, 0),
                ];
            }
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('journeys')->insert($chunk);
        }
        $this->command->info('Journeys: ' . count($rows));

        // 3. Seats: one row per berth per journey.
        //    Sleeper bay of 8: LB MB UB LB MB UB SL SU, repeating.
        //    About 30% of berths are Tatkal quota (TQ): berth numbers ending in 0, 1 or 2.
        $bay      = ['LB', 'MB', 'UB', 'LB', 'MB', 'UB', 'SL', 'SU'];
        $journeys = $trains * self::DAYS;
        $buf      = [];

        for ($j = 1; $j <= $journeys; $j++) {
            for ($c = 1; $c <= self::COACHES; $c++) {
                for ($b = 1; $b <= self::BERTHS; $b++) {
                    $buf[] = [
                        'journey_id' => $j,
                        'coach'      => 'S' . $c,
                        'berth'      => $b,
                        'berth_type' => $bay[($b - 1) % 8],
                        'quota'      => ($b % 10) < 3 ? 'TQ' : 'GN',
                        'status'     => 'AVAILABLE',
                    ];
                    if (count($buf) >= self::CHUNK) {
                        DB::table('seats')->insert($buf);
                        $buf = [];
                    }
                }
            }
            if ($j % 500 === 0) {
                $this->command->info("  seats: journey $j / $journeys");
            }
        }
        if ($buf) {
            DB::table('seats')->insert($buf);
        }

        $this->command->info('Done: ' . DB::table('seats')->count() . ' seat rows.');
    }
}
