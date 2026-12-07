<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One entry of a user's notification history (the bell in the navbar). */
class UserNotification extends Model
{
    protected $table = 'user_notifications';

    protected $fillable = ['user_id', 'type', 'title', 'body', 'link', 'data', 'read_at'];

    protected $casts = [
        'user_id' => 'integer',
        'data' => 'array',
        'read_at' => 'datetime',
    ];
}
