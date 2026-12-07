<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

/**
 * An FCM registration token for one of a user's devices (browser or Android app).
 * last_seen_at is refreshed every time the app starts there; devices not seen for
 * 90 days are pruned daily (model:prune).
 */
class DeviceToken extends Model
{
    use Prunable;

    protected $table = 'device_tokens';

    protected $fillable = ['user_id', 'token', 'token_hash', 'platform', 'last_seen_at'];

    protected $hidden = ['token'];

    protected $casts = [
        'user_id' => 'integer',
        'last_seen_at' => 'datetime',
    ];

    public function prunable(): Builder
    {
        return static::where('last_seen_at', '<', now()->subDays(90))
            ->orWhere(fn ($q) => $q->whereNull('last_seen_at')->where('created_at', '<', now()->subDays(90)));
    }
}
