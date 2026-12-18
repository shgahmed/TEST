<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Model;

class UserPreference extends Model
{
    protected $table = 'iam_user_preferences';

    protected $guarded = ['id'];

    protected $casts = ['notification_channels' => 'array'];
}
