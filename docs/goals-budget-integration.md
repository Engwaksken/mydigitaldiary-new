# Goals and budget integration (P0)

Covers GBI-01 to GBI-08 of the developer specification dated 29 December 2026.

## What the audit found

- There was no expense-to-goal link to reuse. Expenses had only `budget_id`, so the goal link is new.
- Goals are `personal_goals`. `savings_goals` with contributions is a separate module and is not changed here.
- Amounts have no currency column. Each account uses one currency, so budgets, expenses and goals of one user cannot mix currencies (AT-17 does not apply).
- A budget row has a period and a month, and no occurrences. A weekly or annual row is counted once, at the amount entered.
- Idempotent writes (`X-Idempotency-Key`) and offline conflicts (`X-Offline-Base-Updated-At`, 409) already existed. Budget edits now use the conflict check too.

## Rules

- **A budget is a plan.** Linking one never changes a goal's progress.
- **The expense keeps its own goal**, in `personal_goal_id` and `goal_link_source` (`inherited`, `manual`, `none`). Relinking or deleting a budget leaves past expenses alone. This includes the automatic expense of a budget ticked as paid.
- **`tracking_metric = spending`** makes linked expenses the goal's progress. Existing goals have no metric and work exactly as before. When a goal is switched to spending, the current value it had is kept as `opening_value`. If that value already included expenses that are linked to the goal, they count twice, so correct it before switching.
- Archived goals keep their links but take no new ones.
- A goal with linked budgets or expenses cannot be deleted.
- Archived expenses still count, as they already do for budget spending.

## API

| Request | Change |
|---|---|
| `GET personal-goals/options?q=&include[]=` | New. Goals for the pickers |
| `GET personal-goals/{id}/funding` | New. Target, actual, planned, used, coverage, unfunded, suggested amounts, latest 20 budgets |
| `GET personal-goals/{id}/progress` | Adds `funding` |
| `POST/PUT personal-goals` | Accepts `tracking_metric` (`manual`, `spending`) |
| `DELETE personal-goals/{id}`, `bulk-delete` | 422 when the goal is in use |
| `GET budgets?personal_goal_id=` | New filter, all months unless `month` is given |
| `POST/PUT budgets` | Accepts `personal_goal_id`. Key left out = unchanged, `null` = unlink |
| `POST/PUT expenses` | Accepts `personal_goal_id` and `goal_link_source`. Key left out = the budget's goal. A stale `inherited` goal answers 409 |
| `GET expenses/budget-options` | Items add `goal_id` and `goal_title` |

Another user's goal gets the same answer as one that does not exist.

## Release order

1. Back up the database. Note row counts and `SUM(amount)` of `budgets` and `expenses`.
2. Deploy the backend and run migration `2026_12_29_000001_link_budgets_and_expenses_to_goals`. It only adds nullable columns and indexes.
3. Compare the counts and sums. They must be the same, and every `personal_goal_id` must be null.
4. Release the mobile app. Older versions keep working.

**Rollback:** put back the previous code and leave the new columns in place. The migration's `down()` drops the links people have made, so do not use it in an emergency.

## Not in this release

GBI-09 to GBI-14: recurring series and occurrences, due-date reminders, savings-transfer and income metrics, annual planner and cash-flow forecast, reports and AI suggestions. Of the acceptance tests, AT-10, 11, 12, 14, 15, 23, 25, 26, 28 and 29 belong to that work. There is no feature flag.

Tests: `tests/Feature/GoalBudgetLinkTest.php` here, and `test/goal_budget_link_test.dart` in the mobile app.
