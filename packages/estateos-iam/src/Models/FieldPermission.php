<?php

namespace EstateOS\IAM\Models;

use Illuminate\Database\Eloquent\Model;

class FieldPermission extends Model
{
    protected $table = 'iam_field_permissions';

    protected $guarded = ['id'];

}
