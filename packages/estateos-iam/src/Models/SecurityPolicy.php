<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Model;

class SecurityPolicy extends Model
{
    protected $table = 'iam_security_policies';

    protected $guarded = ['id'];

    protected $casts = ['value' => 'array'];
}
