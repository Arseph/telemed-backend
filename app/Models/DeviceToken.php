<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An FCM registration token for one of a user's devices (browser or Android app). */
class DeviceToken extends Model
{
    protected $table = 'device_tokens';

    protected $fillable = ['user_id', 'token', 'token_hash', 'platform', 'last_seen_at'];

    protected $hidden = ['token'];

    protected $casts = [
        'user_id' => 'integer',
        'last_seen_at' => 'datetime',
    ];
}
