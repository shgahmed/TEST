<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Model;

class UserProfile extends Model
{
    protected $table = 'iam_user_profiles';

    protected $guarded = ['id'];

    protected $hidden = ['failed_login_count', 'login_locked_until'];

    protected $casts = [
        'is_platform_admin' => 'bool',
        'is_service_account' => 'bool',
        'must_change_password' => 'bool',
        'login_locked_until' => 'datetime',
        'last_login_at' => 'datetime',
        'password_changed_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(config('iam.user_model'), 'user_id');
    }

    public function manager()
    {
        return $this->belongsTo(config('iam.user_model'), 'manager_user_id');
    }
}
