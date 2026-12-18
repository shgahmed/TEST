<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Model;

class StatusHistory extends Model
{
    protected $table = 'iam_status_history';

    protected $guarded = ['id'];

    public const UPDATED_AT = null;
}
