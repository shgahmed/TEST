<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Model;

class ScopeSet extends Model
{
    protected $table = 'iam_scope_sets';

    protected $guarded = ['id'];

    public function entries()
    {
        return $this->hasMany(ScopeEntry::class);
    }
}
