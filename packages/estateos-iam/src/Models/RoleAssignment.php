<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class RoleAssignment extends Model
{
    protected $table = 'iam_role_assignments';

    protected $guarded = ['id'];

    protected $casts = ['starts_at' => 'datetime', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    public function membership()
    {
        return $this->belongsTo(Membership::class);
    }

    public function scopeSet()
    {
        return $this->belongsTo(ScopeSet::class);
    }

    public function scopeActiveNow(Builder $q): Builder
    {
        $now = now();

        return $q->whereNull('revoked_at')
            ->where('starts_at', '<=', $now)
            ->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', $now));
    }
}
