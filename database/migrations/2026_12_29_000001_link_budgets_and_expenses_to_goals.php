<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Optional goal links on Budgets and Expenses. Additive only: every column
 * is nullable, and existing rows stay unlinked.
 *
 * expenses.goal_link_source   inherited (from the budget), manual or none
 *                             (the user cleared the budget's goal).
 * personal_goals.tracking_metric
 *                             null/manual: progress works as it always has;
 *                             spending: linked expenses are the progress.
 * personal_goals.opening_value
 *                             progress a spending goal had before its linked
 *                             expenses started counting.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['budgets', 'expenses'] as $name) {
            if (Schema::hasTable($name) && ! Schema::hasColumn($name, 'personal_goal_id')) {
                Schema::table($name, function (Blueprint $table) {
                    // Deleting a goal in use is refused by the app; if a goal
                    // does go, its financial history must survive it.
                    $table->foreignId('personal_goal_id')->nullable()
                        ->constrained('personal_goals')->nullOnDelete();
                    $table->index(['personal_goal_id', 'user_id']);
                });
            }
        }

        if (Schema::hasTable('expenses') && ! Schema::hasColumn('expenses', 'goal_link_source')) {
            Schema::table('expenses', function (Blueprint $table) {
                $table->string('goal_link_source', 20)->nullable();
            });
        }

        Schema::table('personal_goals', function (Blueprint $table) {
            if (! Schema::hasColumn('personal_goals', 'tracking_metric')) {
                $table->string('tracking_metric', 20)->nullable();
            }
            if (! Schema::hasColumn('personal_goals', 'opening_value')) {
                $table->decimal('opening_value', 15, 2)->nullable();
            }
        });
    }

    /** Drops the links. In an emergency roll back the code, not this. */
    public function down(): void
    {
        foreach (['budgets', 'expenses'] as $name) {
            if (Schema::hasColumn($name, 'personal_goal_id')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->dropForeign(['personal_goal_id']);
                    $table->dropIndex(['personal_goal_id', 'user_id']);
                    $table->dropColumn('personal_goal_id');
                });
            }
        }

        if (Schema::hasColumn('expenses', 'goal_link_source')) {
            Schema::table('expenses', fn (Blueprint $table) => $table->dropColumn('goal_link_source'));
        }

        foreach (['tracking_metric', 'opening_value'] as $column) {
            if (Schema::hasColumn('personal_goals', $column)) {
                Schema::table('personal_goals', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
