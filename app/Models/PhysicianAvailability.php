<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One recurring weekly block of a physician's teleconsultation hours. */
class PhysicianAvailability extends Model
{
    protected $table = 'physician_availabilities';

    protected $fillable = ['user_id', 'day_of_week', 'start_time', 'end_time', 'slot_minutes'];

    protected $casts = [
        'user_id' => 'integer',
        'day_of_week' => 'integer',
        'slot_minutes' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
