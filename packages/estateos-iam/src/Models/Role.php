<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Role extends Model
{
    protected $table = 'iam_roles';

    protected $guarded = ['id'];

    protected $casts = ['is_protected' => 'bool', 'is_system' => 'bool', 'version' => 'int'];

    public function permissions()
    {
        return $this->hasMany(RolePermission::class);
    }

    public function assignments()
    {
        return $this->hasMany(RoleAssignment::class);
    }

    /** Roles visible inside an organization: its own roles plus platform templates. */
    public function scopeForOrganization(Builder $q, int $orgId): Builder
    {
        return $q->where(fn ($w) => $w->where('organization_id', $orgId)->orWhereNull('organization_id'));
    }
}
