<?php

namespace EstateOS\IAM\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Tenant-specific relationship between a global user identity and an organization.
 * Status, type, validity window and lock metadata live here (spec section 2).
 */
class Membership extends Model
{
    public const TYPES = ['super_admin', 'admin', 'general', 'read_only', 'external'];

    public const STATUSES = ['pending', 'active', 'inactive', 'suspended', 'expired', 'archived'];

    protected $table = 'iam_memberships';

    protected $guarded = ['id'];

    protected $casts = [
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'locked_at' => 'datetime',
        'locked_until' => 'datetime',
        'version' => 'int',
    ];

    public function user()
    {
        return $this->belongsTo(config('iam.user_model'), 'user_id');
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function profile()
    {
        return $this->hasOne(UserProfile::class, 'user_id', 'user_id');
    }

    public function roleAssignments()
    {
        return $this->hasMany(RoleAssignment::class);
    }

    public function directGrants()
    {
        return $this->hasMany(UserPermission::class);
    }

    public function statusHistory()
    {
        return $this->hasMany(StatusHistory::class)->orderByDesc('id');
    }

    public function isLocked(?CarbonInterface $now = null): bool
    {
        $now ??= now();

        return $this->locked_at !== null && ($this->locked_until === null || $this->locked_until->gt($now));
    }

    public function isPrivileged(): bool
    {
        return in_array($this->user_type, config('iam.mfa.privileged_types', []), true);
    }

    /**
     * The single synchronous validity check used on every protected request.
     * Returns null when valid, otherwise a machine reason.
     */
    public function invalidReason(?CarbonInterface $now = null): ?string
    {
        $now ??= now();
        if ($this->status !== 'active') {
            return 'status_'.$this->status;
        }
        if ($this->starts_at && $this->starts_at->gt($now)) {
            return 'not_yet_effective';
        }
        if ($this->expires_at && $this->expires_at->lte($now)) {
            return 'expired';
        }
        if ($this->isLocked($now)) {
            return 'locked';
        }

        return null;
    }

    /** Mutually exclusive dashboard bucket at snapshot time (spec section 10). */
    public function displayStatus(?CarbonInterface $now = null): string
    {
        $now ??= now();
        if ($this->status === 'active' && $this->expires_at && $this->expires_at->lte($now)) {
            return 'expired';
        }
        if ($this->status === 'active' && $this->isLocked($now)) {
            return 'locked';
        }

        return $this->status;
    }

    public function scopeValidNow(Builder $q): Builder
    {
        $now = now();

        return $q->where('status', 'active')
            ->where('starts_at', '<=', $now)
            ->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->where(fn ($w) => $w->whereNull('locked_at')->orWhere(fn ($x) => $x->whereNotNull('locked_until')->where('locked_until', '<=', $now)));
    }
}
