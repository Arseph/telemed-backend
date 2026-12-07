<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A date (or a time range on it) a physician takes no teleconsultations: leave, holiday, emergency. */
class PhysicianDayOff extends Model
{
    protected $table = 'physician_days_off';

    // start_time/end_time null = the whole day, otherwise only that time range
    protected $fillable = ['user_id', 'date', 'start_time', 'end_time', 'reason'];

    protected $casts = [
        'user_id' => 'integer',
        'date' => 'date:Y-m-d',
    ];

    public function isWholeDay(): bool
    {
        return !$this->start_time || !$this->end_time;
    }
}
