<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Model;

class LoginEvent extends Model
{
    protected $table = 'iam_login_events';

    protected $guarded = ['id'];

    public const UPDATED_AT = null;

    protected $casts = ['created_at' => 'datetime'];
}
