<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Model;

class SessionMetadata extends Model
{
    protected $table = 'iam_session_metadata';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = ['authenticated_at' => 'datetime', 'last_seen_at' => 'datetime', 'revoked_at' => 'datetime'];
}
