<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Model;

class IamNotification extends Model
{
    protected $table = 'iam_notifications';

    protected $guarded = ['id'];

    public const UPDATED_AT = null;

    protected $casts = ['mandatory' => 'bool', 'read_at' => 'datetime', 'created_at' => 'datetime'];
}
