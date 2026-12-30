<?php

namespace App\Models;

use App\Services\BudgetReminderService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Schema;

class Budget extends Model
{
    use HasFactory;

    /** Tells the "Remind me" reminder from others linked to a budget. */
    public const REMINDER_SIGNATURE = 'budget:remind-me';

    protected static function booted(): void
    {
        static::updated(function (Budget $budget): void {
            if ($budget->wasChanged(['category', 'amount', 'is_expensed', 'is_archived'])) {
                app(BudgetReminderService::class)->refresh($budget);
            }
        });
        static::deleted(fn (Budget $budget) => app(BudgetReminderService::class)->delete($budget));
    }

    protected $fillable = [
        'user_id',
        'source_budget_id',
        'personal_goal_id',
        'category',
        'amount',
        'period',
        'month_year',
        'notes',
        'is_expensed',
        'expensed_at',
        'application_type',
        'debt_id',
        'applied_amount',
        'auto_expense_id',
        'is_archived',
        'import_source',
        'import_filename',
        'import_confidence',
        'import_metadata',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'applied_amount' => 'decimal:2',
        'is_expensed' => 'boolean',
        'expensed_at' => 'date',
        'is_archived' => 'boolean',
        'import_confidence' => 'decimal:2',
        'import_metadata' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function personalGoal(): BelongsTo
    {
        return $this->belongsTo(PersonalGoal::class);
    }

    /** The optional "Remind me", see BudgetReminderService. */
    public function reminder(): HasOne
    {
        return $this->hasOne(Reminder::class, 'source_id')
            ->where('source_type', self::class)
            ->where('source_signature', self::REMINDER_SIGNATURE);
    }

    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    /**
     * Every Expense linked to this Budget: user-entered partial spending
     * plus, when the "mark as paid" checkbox is ticked, the single
     * automatic Expense referenced by auto_expense_id.
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /**
     * Adds a spent_amount aggregate in the same query (no N+1). Call
     * appendSpending() on each loaded model to derive the other fields.
     */
    public function scopeWithSpending(Builder $query): Builder
    {
        if (! Schema::hasColumn('expenses', 'budget_id')) {
            return $query;
        }

        return $query->withSum([
            'expenses as spent_amount' => fn ($expenses) => $expenses
                ->whereColumn('expenses.user_id', 'budgets.user_id'),
        ], 'amount');
    }

    /**
     * Computes spent/remaining/overspent/completed from the withSum
     * aggregate (or lazily, for a single model loaded without it) and
     * sets them as attributes so they are serialised in JSON responses.
     *
     * Overspending is allowed: remaining_amount may be negative.
     */
    public function appendSpending(): static
    {
        $spent = array_key_exists('spent_amount', $this->attributes)
            ? (float) ($this->attributes['spent_amount'] ?? 0)
            : (Schema::hasColumn('expenses', 'budget_id')
                ? (float) $this->expenses()
                    ->where('user_id', $this->user_id)
                    ->sum('amount')
                : 0.0);

        // A ticked debt payment reduces the debt instead of adding an Expense.
        if ($this->is_expensed && $this->application_type === 'debt_payment') {
            $spent += (float) $this->applied_amount;
        }

        $amount = (float) $this->amount;
        $spent = round($spent, 2);

        $this->setAttribute('spent_amount', $spent);
        $this->setAttribute('remaining_amount', round($amount - $spent, 2));
        $this->setAttribute('is_overspent', $spent > $amount);
        $this->setAttribute('is_completed', $amount > 0 && $spent >= $amount);

        return $this;
    }

    /** The status shown on the Budgets page. */
    public function paymentLabel(): string
    {
        return match (true) {
            $this->is_expensed && $this->application_type === 'debt_payment' => 'Debt Paid',
            (bool) $this->is_expensed => 'In Expenses',
            $this->spent_amount > 0 && $this->remaining_amount > 0 => 'Part paid',
            $this->spent_amount > 0 => 'Fully spent',
            default => 'Not paid',
        };
    }

    /** The Budgets page's status filter, with the same statuses as the app. */
    public function spendingStatus(): string
    {
        return match (true) {
            $this->remaining_amount < 0 => 'over',
            (bool) $this->is_expensed => 'spent',
            $this->spent_amount > 0 && $this->remaining_amount > 0 => 'partly',
            $this->spent_amount > 0 => 'spent',
            default => 'unspent',
        };
    }

    /** What is still to be spent; a ticked item is settled, so only overspending counts. */
    public function openBalance(): float
    {
        $left = (float) $this->remaining_amount;

        return $this->is_expensed ? min(0.0, $left) : $left;
    }
}
