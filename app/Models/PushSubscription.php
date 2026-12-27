<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Minishlink\WebPush\ContentEncoding;
use NotificationChannels\WebPush\PushSubscription as BasePushSubscription;

class PushSubscription extends BasePushSubscription
{
    protected $fillable = [
        'endpoint',
        'public_key',
        'auth_token',
        'content_encoding',
        'user_id',
        'role',
        'tenant_id',
        'last_success_at',
        'last_failure_at',
        'last_error',
    ];

    protected $casts = [
        'content_encoding' => ContentEncoding::class,
        'last_success_at' => 'datetime',
        'last_failure_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'tenant_id');
    }

    public function scopeForUser(Builder $query, User $user): Builder
    {
        return $query
            ->where('subscribable_type', $user->getMorphClass())
            ->where('subscribable_id', $user->getKey());
    }
}
