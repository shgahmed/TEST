<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class Export extends Model
{
    use HasUlids;

    protected $table = 'iam_exports';

    protected $guarded = [];

    protected $hidden = ['path'];

    protected $casts = ['filters' => 'array', 'expires_at' => 'datetime'];
}
