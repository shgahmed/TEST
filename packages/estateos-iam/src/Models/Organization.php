<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Model;

class Organization extends Model
{
    protected $table = 'iam_organizations';

    protected $guarded = ['id'];

}
