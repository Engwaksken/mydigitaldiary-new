<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Services\ExpenseBudgetLinkService;
use App\Services\GoalFundingService;
use App\Services\ReceiptExtractionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class ExpenseController extends CrudController
{
    protected string $model = Expense::class;
    protected string $routeName = 'expenses';
    protected string $title = 'Expense';
    protected string $icon = 'fa-solid fa-receipt';
    protected string $accent = 'rose';
    protected string $dateField = 'spent_at';

    /** An expense is money already spent, so there is nothing to be reminded of. */
    protected bool $offersReminder = false;

    /** Value of the budget picker's "+ Add new item" option. */
    private const NEW_BUDGET_ITEM = ExpenseBudgetLinkService::NEW_BUDGET_ITEM;

    protected array $fields = [
        // Rendered by crud/_budget-picker.blade.php; its grouped options are
        // filled in per request by withBudgetOptions().
        ['tab' => 'Expense', 'name' => 'budget_id', 'label' => 'Budget item', 'type' => 'budget-picker', 'table' => 'hidden', 'placeholder' => 'Choose from budget or add new'],
        ['tab' => 'Expense', 'name' => 'amount', 'label' => 'Amount', 'type' => 'number', 'required' => false, 'money' => true, 'placeholder' => 'Enter the amount, or add line items'],
        ['tab' => 'Expense', 'name' => 'category', 'label' => 'Category', 'type' => 'text', 'required' => true, 'placeholder' => 'e.g. Groceries, Rent, Transport'],
        ['tab' => 'Expense', 'name' => 'spent_at', 'label' => 'Date', 'type' => 'date', 'required' => true],
        ['tab' => 'Expense', 'name' => 'personal_goal_id', 'label' => 'Linked goal', 'type' => 'select', 'table' => 'hidden', 'placeholder' => 'No linked goal', 'options' => []],
        ['tab' => 'Details', 'name' => 'payment_method', 'label' => 'Payment Method', 'type' => 'text', 'placeholder' => 'e.g. Cash, Card, Mobile Money'],
        ['tab' => 'Details', 'name' => 'notes', 'label' => 'Notes', 'type' => 'textarea'],
    ];

    protected array $rules = [
        'category' => 'required|string|max:255',
        'amount' => 'nullable|numeric|min:0',
        'spent_at' => 'required|date',
        'payment_method' => 'nullable|string|max:255',
        'notes' => 'nullable|string',
        'items' => 'nullable|array',
        'items.*.description' => 'required_with:items|string|max:255',
        'items.*.quantity' => 'required_with:items|numeric|min:0.01',
        'items.*.unit_price' => 'required_with:items|numeric|min:0',
    ];

    public function index(Request $request)
    {
        $query = Expense::query()
            ->where('user_id', $request->user()->id)
            ->with([
                'items',
                'budget:id,category,month_year',
                ...(app(GoalFundingService::class)->ready() ? ['personalGoal:id,title'] : []),
            ]);

        $view = $this->renderIndex($request, $query);

        // Budget items linked from the rows on this page are always
        // offered too, so editing an older expense keeps its link.
        $pageBudgetIds = collect($view->getData()['items']->items())
            ->pluck('budget_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $pageGoalIds = collect($view->getData()['items']->items())->pluck('personal_goal_id')->filter()->unique()->values()->all();

        return $view->with('fields', $this->withBudgetOptions($request, $pageBudgetIds, $pageGoalIds));
    }

    public function store(Request $request)
    {
        if ($request->boolean('receipt_extract')) {
            return $this->extractReceipt($request);
        }

        $addNewToBudget = $this->normaliseBudgetChoice($request);
        $data = $request->validate($this->rulesFor($request));
        $data['user_id'] = $request->user()->id;

        $items = $data['items'] ?? [];
        unset($data['items'], $data['add_to_budget']);

        if (! empty($items)) {
            $data['amount'] = $this->calculateItemsTotal($items);
        } elseif (! isset($data['amount']) || $data['amount'] === null || $data['amount'] === '') {
            return back()
                ->withErrors([
                    'amount' => 'Enter an amount, or add at least one line item.',
                ])
                ->withInput();
        }

        $data = [...$data, ...app(GoalFundingService::class)->expenseGoal($request, $data['budget_id'] ?? null)];

        // The expense, its budget and its goal change together or not at all.
        $expense = DB::transaction(function () use ($data, $items, $addNewToBudget) {
            $expense = Expense::create($data);

            if (! empty($items)) {
                $this->syncItems($expense, $items);
            }

            if ($addNewToBudget && empty($expense->budget_id)) {
                $this->addToMonthBudget($expense);
            }

            $this->refreshBudgets($expense, [$expense->budget_id]);

            return $expense;
        });

        return redirect()
            ->route('expenses.index')
            ->with('success', $expense->budget_id ? 'Expense created and budget updated.' : 'Expense created.');
    }

    public function update(Request $request, int $id)
    {
        $expense = Expense::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);

        $previousBudgetId = $expense->budget_id;
        $addNewToBudget = $this->normaliseBudgetChoice($request);
        $data = $request->validate($this->rulesFor($request));

        $items = $data['items'] ?? [];
        unset($data['items'], $data['add_to_budget']);

        if (! empty($items)) {
            $data['amount'] = $this->calculateItemsTotal($items);
        } elseif (! isset($data['amount']) || $data['amount'] === null || $data['amount'] === '') {
            return back()
                ->withErrors([
                    'amount' => 'Enter an amount, or add at least one line item.',
                ])
                ->withInput();
        }

        $budgetId = array_key_exists('budget_id', $data) ? $data['budget_id'] : $expense->budget_id;
        $data = [...$data, ...app(GoalFundingService::class)->expenseGoal($request, $budgetId, $expense)];

        DB::transaction(function () use ($request, $expense, $data, $items, $addNewToBudget, $previousBudgetId) {
            $expense->update($data);

            if ($request->has('items')) {
                $this->syncItems($expense, $items);
            }

            if ($addNewToBudget && empty($expense->budget_id)) {
                $this->addToMonthBudget($expense);
            }

            $this->refreshBudgets($expense, [$previousBudgetId, $expense->budget_id]);
        });

        return redirect()
            ->route('expenses.index')
            ->with('success', 'Expense updated.');
    }

    /**
     * The budget picker submits a Budget id, '' (no link) or 'new'
     * ("+ Add new item"). 'new' means no link yet; returns whether the
     * user also asked to add the new item to that month's budget. A form
     * that doesn't send budget_id at all leaves an existing link alone.
     */
    private function normaliseBudgetChoice(Request $request): bool
    {
        if (! $request->has('budget_id')) {
            return false;
        }

        $choice = $request->input('budget_id');

        if ($choice === self::NEW_BUDGET_ITEM) {
            $request->merge(['budget_id' => null]);

            return $request->boolean('add_to_budget');
        }

        if ($choice === '') {
            $request->merge(['budget_id' => null]);
        }

        return false;
    }

    private function rulesFor(Request $request): array
    {
        $rules = $this->rules;
        $rules['add_to_budget'] = 'nullable|boolean';

        if (Schema::hasColumn('expenses', 'budget_id')) {
            // Only the user's own Budget items can be linked; another
            // user's id fails validation like a missing one.
            $rules['budget_id'] = [
                'nullable',
                'integer',
                Rule::exists('budgets', 'id')->where(
                    fn ($query) => $query->where('user_id', $request->user()->id)
                ),
            ];
        }

        return $rules;
    }

    public function bulkDestroy(Request $request)
    {
        // A bulk delete raises no model events, so refresh the goals here.
        $goals = app(GoalFundingService::class);
        $goalIds = $goals->ready()
            ? Expense::where('user_id', $request->user()->id)
                ->whereIn('id', array_filter((array) $request->input('ids'), 'is_numeric'))
                ->pluck('personal_goal_id')
            : [];

        return DB::transaction(function () use ($request, $goals, $goalIds) {
            $response = parent::bulkDestroy($request);
            $goals->sync($goalIds);

            return $response;
        });
    }

    private function links(): ExpenseBudgetLinkService
    {
        return app(ExpenseBudgetLinkService::class);
    }

    /** See ExpenseBudgetLinkService::addToMonthBudget(). */
    private function addToMonthBudget(Expense $expense): void
    {
        $this->links()->addToMonthBudget($expense);
    }

    /** See ExpenseBudgetLinkService::refreshBudgets(). */
    private function refreshBudgets(Expense $expense, array $budgetIds): void
    {
        $this->links()->refreshBudgets($expense, $budgetIds);
    }

    /**
     * The expense form's fields with the budget picker's options: the
     * user's expense-type Budget items for last month, this month and next
     * month (plus weekly/annual items and any ids in $alsoInclude), grouped
     * by budget, each with its planned and remaining amount. One query.
     */
    private function withBudgetOptions(Request $request, array $alsoInclude = [], array $goalIds = []): array
    {
        $groups = $this->links()->groupedOptions($request->user(), $alsoInclude);

        $options = [];
        foreach ($groups as $groupLabel => $items) {
            foreach ($items as $item) {
                $options[$item['id']] = $item['category'] . ' (' . $groupLabel . ')';
            }
        }

        $currentMonthLabel = Carbon::now()->format('F Y');

        // Goals the listed budgets bring along must be selectable too.
        $goals = app(GoalFundingService::class);
        $goalIds = array_merge($goalIds, collect($groups)->flatten(1)->pluck('goal_id')->filter()->all());
        $goalOptions = $goals->ready()
            ? $goals->options($request->user(), $goalIds)->pluck('title', 'id')->all()
            : null;
        $fields = array_filter($this->fields, fn (array $field) => $goalOptions !== null || $field['name'] !== 'personal_goal_id');

        return $this->viewFields(array_map(function (array $field) use ($groups, $options, $currentMonthLabel, $goalOptions) {
            if ($field['name'] === 'budget_id') {
                $field['groups'] = $groups;
                $field['options'] = $options;
                $field['current_month_label'] = $currentMonthLabel;
            } elseif ($field['name'] === 'personal_goal_id') {
                $field['options'] = $goalOptions;
            }

            return $field;
        }, array_values($fields)));
    }

    private function syncItems(Expense $expense, array $items): void
    {
        $expense->items()->delete();

        foreach ($items as $item) {
            $quantity = (float) $item['quantity'];
            $unitPrice = (float) $item['unit_price'];

            $expense->items()->create([
                'description' => $item['description'],
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'total_price' => $quantity * $unitPrice,
            ]);
        }
    }

    private function calculateItemsTotal(array $items): float
    {
        return (float) collect($items)->sum(
            static fn (array $item): float =>
                (float) $item['quantity'] * (float) $item['unit_price']
        );
    }

    private function extractReceipt(Request $request): JsonResponse
    {
        if (\App\Services\Ai\AiRateLimit::exceeded('receipt', $request->user()->id, 10)) {
            return response()->json([
                'message' => 'Too many receipt scans in a short time. Please wait a minute and try again.',
            ], 429);
        }

        $request->validate([
            'receipt_file' => 'required|file|max:12288|mimes:pdf,jpg,jpeg,png,webp',
        ]);

        try {
            $data = app(ReceiptExtractionService::class)->extract(
                $request->user(),
                $request->file('receipt_file')
            );

            return response()->json([
                'message' => 'Receipt extracted. Review the details, then save the expense.',
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    protected function stats(Request $request): array
    {
        $userId = $request->user()->id;

        $monthStart = now()->startOfMonth()->toDateString();
        $monthEnd = now()->endOfMonth()->toDateString();

        $yearStart = now()->startOfYear()->toDateString();
        $yearEnd = now()->endOfYear()->toDateString();

        $base = Expense::query()
            ->where('user_id', $userId);

        $thisMonth = (clone $base)
            ->whereDate('spent_at', '>=', $monthStart)
            ->whereDate('spent_at', '<=', $monthEnd)
            ->sum('amount');

        $thisYear = (clone $base)
            ->whereDate('spent_at', '>=', $yearStart)
            ->whereDate('spent_at', '<=', $yearEnd)
            ->sum('amount');

        $topCategory = (clone $base)
            ->whereDate('spent_at', '>=', $monthStart)
            ->whereDate('spent_at', '<=', $monthEnd)
            ->selectRaw('category, SUM(amount) AS total')
            ->groupBy('category')
            ->orderByDesc('total')
            ->first();

        $monthBudget = $this->monthBudgetTotal($request);

        return [
            [
                'label' => 'This month',
                'value' => money($thisMonth),
                'icon' => 'fa-solid fa-receipt',
                'color' => 'rose',
            ],
            [
                'label' => 'Of this month\'s budget',
                'value' => $monthBudget > 0
                    ? round(((float) $thisMonth / $monthBudget) * 100) . '% of ' . format_short_money($monthBudget)
                    : 'No budget yet',
                'icon' => 'fa-solid fa-wallet',
                'color' => $monthBudget > 0 && (float) $thisMonth > $monthBudget ? 'amber' : 'emerald',
                'route' => route('budgets.index'),
            ],
            [
                'label' => 'Top category (this month)',
                'value' => $topCategory
                    ? $topCategory->category . ' (' . format_money($topCategory->total) . ')'
                    : '-',
                'icon' => 'fa-solid fa-chart-pie',
                'color' => 'orange',
            ],
            [
                'label' => 'This year',
                'value' => money($thisYear),
                'icon' => 'fa-solid fa-calendar-days',
                'color' => 'teal',
            ],
        ];
    }

    /** Planned total of this month's monthly expense Budget items (0 when none). */
    private function monthBudgetTotal(Request $request): float
    {
        return $this->links()->monthBudgetTotal($request->user());
    }

    protected function nudge(Request $request): ?string
    {
        return $this->links()->nudge($request->user());
    }

    protected function chart(Request $request): ?array
    {
        $userId = $request->user()->id;

        $monthStart = now()->startOfMonth()->toDateString();
        $monthEnd = now()->endOfMonth()->toDateString();

        $byCategory = Expense::query()
            ->where('user_id', $userId)
            ->whereDate('spent_at', '>=', $monthStart)
            ->whereDate('spent_at', '<=', $monthEnd)
            ->selectRaw('category, SUM(amount) AS total')
            ->groupBy('category')
            ->orderByDesc('total')
            ->pluck('total', 'category');

        if ($byCategory->isEmpty()) {
            return null;
        }

        return [
            'type' => 'doughnut',
            'title' => 'Spending by Category (this month)',
            'labels' => $byCategory->keys()->all(),
            'datasets' => [
                [
                    'data' => $byCategory
                        ->values()
                        ->map(static fn ($value): float => (float) $value)
                        ->all(),
                ],
            ],
        ];
    }
}
