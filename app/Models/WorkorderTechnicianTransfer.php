<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkorderTechnicianTransfer extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['transferred_at' => 'datetime'];

    public function fromUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id')->withTrashed();
    }

    public function toUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id')->withTrashed();
    }

    public function scopeParticipant(Builder $query, int $userId): Builder
    {
        return $query->where(function (Builder $sides) use ($userId) {
            foreach (['from', 'to'] as $side) {
                $sides->orWhere(fn (Builder $match) => $match->where($side.'_user_id', $userId)
                    ->whereHas($side.'User.role', fn (Builder $role) => $role->whereNotIn('name', ['Admin', 'Shipping'])));
            }
        });
    }

    public function scopeParticipantName(Builder $query, string $like): Builder
    {
        return $query->where(function (Builder $sides) use ($like) {
            foreach (['from', 'to'] as $side) {
                $sides->orWhere(fn (Builder $match) => $match->where($side.'_name', 'like', $like)
                    ->whereHas($side.'User.role', fn (Builder $role) => $role->whereNotIn('name', ['Admin', 'Shipping'])));
            }
        });
    }
}
