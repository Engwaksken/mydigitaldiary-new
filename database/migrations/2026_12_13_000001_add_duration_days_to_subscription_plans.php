<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Weekly billing: a plan may run for a number of days (7 = weekly)
 * instead of months. Adds a Weekly individual plan that starts
 * DISABLED with a placeholder price - an administrator sets the real
 * price and switches it on in Admin -> Subscription Plans.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('subscription_plans', 'duration_days')) {
            Schema::table('subscription_plans', function (Blueprint $table) {
                $table->unsignedSmallInteger('duration_days')->nullable()->after('duration_months');
            });
        }

        if (DB::table('subscription_plans')->where('key', 'weekly')->doesntExist()) {
            $row = [
                'key' => 'weekly',
                'name' => 'Weekly',
                'duration_months' => null,
                'duration_days' => 7,
                'discount_percent' => 0,
                'flat_price' => 2.50,
                'is_enabled' => false,
                'sort_order' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ];

            foreach ([
                'category' => 'individual',
                'individual_tier' => 'starter',
                'included_seats' => 1,
                'additional_user_price' => 0,
                'color' => '#0E7490',
            ] as $column => $value) {
                if (Schema::hasColumn('subscription_plans', $column)) {
                    $row[$column] = $value;
                }
            }

            DB::table('subscription_plans')->insert($row);
        }
    }

    public function down(): void
    {
        DB::table('subscription_plans')->where('key', 'weekly')->delete();

        if (Schema::hasColumn('subscription_plans', 'duration_days')) {
            Schema::table('subscription_plans', function (Blueprint $table) {
                $table->dropColumn('duration_days');
            });
        }
    }
};
