<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Authorization\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use MaaleArna\Arna\Core\Auth\Models\User;

final class PlatformAccessAssignment extends Model
{
    public const SUBJECT_USER = 'user';
    public const SUBJECT_GROUP = 'group';
    public const SUBJECT_ROLE = 'role';
    public const SUBJECT_TENANT = 'tenant';

    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';

    protected $table = 'platform_access_assignments';

    protected $fillable = [
        'tenant_id', 'subject_type', 'subject_id', 'application_id', 'granted_by', 'approved_by',
        'approval_reference', 'owner_signature_verified_at', 'revoked_by', 'status', 'reason', 'starts_at', 'ends_at', 'revoked_at',
    ];

    protected $casts = [
        'starts_at' => 'datetime', 'ends_at' => 'datetime', 'revoked_at' => 'datetime', 'owner_signature_verified_at' => 'datetime',
    ];

    public function grantor(): BelongsTo { return $this->belongsTo(User::class, 'granted_by'); }
    public function approver(): BelongsTo { return $this->belongsTo(User::class, 'approved_by'); }
    public function revoker(): BelongsTo { return $this->belongsTo(User::class, 'revoked_by'); }

    public function isEffective(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && $this->approved_by !== null
            && $this->approval_reference !== null
            && $this->owner_signature_verified_at !== null
            && $this->approved_by !== $this->granted_by
            && $this->revoked_at === null
            && DB::table('platform_access_approval_challenges')
                ->where('challenge_uuid', $this->approval_reference)
                ->where('assignment_id', $this->id)
                ->where('status', 'consumed')
                ->whereNotNull('owner_signed_at')
                ->where('approved_by', $this->approved_by)
                ->where('requester_id', $this->granted_by)
                ->whereColumn('owner_signer_id', '!=', 'requester_id')
                ->whereColumn('owner_signer_id', '!=', 'approved_by')
                ->exists()
            && DB::table('platform_applications')->where('id', $this->application_id)->where('is_active', true)->exists()
            && ($this->starts_at === null || $this->starts_at->lte(now()))
            && ($this->ends_at === null || $this->ends_at->gt(now()));
    }
}
