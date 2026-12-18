<?php

namespace EstateOS\IAM\Models;

use LogicException;
use Illuminate\Database\Eloquent\Model;

/** Append-only. Written only by EstateOS\IAM\Services\AuditLogger. */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'iam_audit_logs';

    protected $guarded = ['id'];

    protected $hidden = ['session_hash', 'prev_hash'];

    protected $casts = ['before' => 'array', 'after' => 'array', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit logs are append-only.'));
        static::deleting(fn () => throw new LogicException('Audit logs are deleted only by the retention job.'));
    }

    public function actor()
    {
        return $this->belongsTo(config('iam.user_model'), 'actor_id');
    }
}
