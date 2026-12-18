<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Model;

class RolePermission extends Model
{
    protected $table = 'iam_role_permissions';

    protected $guarded = ['id'];

    protected $casts = ['conditions' => 'array'];

    public function permission()
    {
        return $this->belongsTo(Permission::class);
    }
}
