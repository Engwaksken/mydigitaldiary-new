<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An opted-in tester total an admin read in Play Console, which stays the authority on opt-ins. */
class PlayTestSnapshot extends Model
{
    protected $fillable = ['opted_in_count', 'observed_on', 'note', 'recorded_by'];

    protected $casts = ['opted_in_count' => 'integer', 'observed_on' => 'date'];

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
