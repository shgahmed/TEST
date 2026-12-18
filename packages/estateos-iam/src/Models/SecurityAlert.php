<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Model;

class SecurityAlert extends Model
{
    protected $table = 'iam_security_alerts';

    protected $guarded = ['id'];

    protected $casts = ['details' => 'array', 'acknowledged_at' => 'datetime', 'resolved_at' => 'datetime'];
}
