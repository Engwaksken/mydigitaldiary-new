<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class PersonalGoal extends Model
{
    /** Progress is the total of the Expenses linked to the goal. */
    public const METRIC_SPENDING = 'spending';

    protected $fillable = ['user_id','module','title','description','start_date','target_date','target_value','current_value','tracking_metric','progress_percent','status','priority','notes','reminder_at','is_archived'];
    public function user(){ return $this->belongsTo(User::class); }
    public function annualPlans(){ return $this->hasMany(Plan::class, 'personal_goal_id'); }
    public function dailyTasks(){ return $this->hasMany(DailyPlanItem::class, 'personal_goal_id'); }
    public function projectTasks(){ return $this->hasMany(ProjectTask::class, 'personal_goal_id'); }
    public function budgets(){ return $this->hasMany(Budget::class, 'personal_goal_id'); }
    public function expenses(){ return $this->hasMany(Expense::class, 'personal_goal_id'); }
    public function milestones(){ return $this->hasMany(GoalMilestone::class, 'personal_goal_id')->orderBy('sort_order')->orderBy('target_date'); }
    public function checkins(){ return $this->hasMany(GoalCheckin::class, 'personal_goal_id')->latest('week_start'); }
    public function reflections(){ return $this->hasMany(GoalReflection::class, 'personal_goal_id')->latest('reflected_on')->latest('id'); }

    protected $casts = ['start_date'=>'date','target_date'=>'date','target_value'=>'decimal:2','current_value'=>'decimal:2','opening_value'=>'decimal:2','progress_percent'=>'integer','reminder_at'=>'datetime','is_archived'=>'boolean'];

    /**
     * progress_percent is a NOT NULL column, but the field is optional on the
     * form/API (it's derived from target_value/current_value and recalculated
     * on save). Coerce null to 0 here so a blank field never violates the
     * NOT NULL constraint before the saved-event recalc kicks in.
     */
    protected function setProgressPercentAttribute($value): void
    {
        $this->attributes['progress_percent'] = $value === null ? 0 : (int) $value;
    }

    /**
     * A completed goal reads as 100% everywhere. The column keeps the
     * progress it had, so unticking a goal brings that back.
     */
    protected function getProgressPercentAttribute($value): int
    {
        return ($this->attributes['status'] ?? null) === 'completed' ? 100 : (int) $value;
    }

    public function tracksSpending(): bool
    {
        return ($this->attributes['tracking_metric'] ?? null) === self::METRIC_SPENDING;
    }

    protected static function booted(): void
    {
        // A spending goal's current value belongs to its Expenses. Whatever it
        // held when tracking started is kept as opening progress; after that,
        // the value an edit form sends back is ignored.
        static::saving(function (self $goal): void {
            if (! $goal->tracksSpending()) {
                if (($goal->attributes['opening_value'] ?? null) !== null) $goal->attributes['opening_value'] = null;
            } elseif ($goal->getRawOriginal('tracking_metric') === self::METRIC_SPENDING) {
                $goal->attributes['current_value'] = $goal->getRawOriginal('current_value');
            } else {
                $goal->attributes['opening_value'] = $goal->attributes['current_value'] ?? 0;
            }
        });

        // The edit form of a completed goal sends back the 100 it was shown.
        static::updating(function (self $goal): void {
            if ($goal->getRawOriginal('status') === 'completed' && (int) $goal->getAttributes()['progress_percent'] === 100) {
                $goal->attributes['progress_percent'] = $goal->getRawOriginal('progress_percent');
            }
        });
    }

    /** Average progress of the goals in $query, counting completed ones as 100%. */
    public static function averageProgress($query): int
    {
        return (int) round((float) $query->avg(DB::raw("CASE WHEN status = 'completed' THEN 100 ELSE progress_percent END")));
    }
}
