<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Model;

class Permission extends Model
{
    protected $table = 'iam_permissions';

    protected $guarded = ['id'];

    protected $casts = ['is_sensitive' => 'bool', 'deprecated_at' => 'datetime'];
}
