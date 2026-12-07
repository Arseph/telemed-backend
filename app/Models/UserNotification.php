<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

/**
 * One entry of a user's notification history (the bell in the navbar).
 * Pruned daily (model:prune): read ones after 30 days, any after 90 days.
 */
class UserNotification extends Model
{
    use Prunable;

    public const KEEP_READ_DAYS = 30;

    public const KEEP_DAYS = 90;

    protected $table = 'user_notifications';

    protected $fillable = ['user_id', 'type', 'title', 'body', 'link', 'data', 'read_at'];

    protected $casts = [
        'user_id' => 'integer',
        'data' => 'array',
        'read_at' => 'datetime',
    ];

    public function prunable(): Builder
    {
        return static::where(fn ($q) => $q
            ->where('created_at', '<', now()->subDays(self::KEEP_DAYS))
            ->orWhere(fn ($q) => $q->whereNotNull('read_at')->where('created_at', '<', now()->subDays(self::KEEP_READ_DAYS))));
    }
}
