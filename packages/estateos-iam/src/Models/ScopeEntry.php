<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Model;

class ScopeEntry extends Model
{
    protected $table = 'iam_scope_entries';

    protected $guarded = ['id'];

    protected $casts = ['include_descendants' => 'bool'];
}
