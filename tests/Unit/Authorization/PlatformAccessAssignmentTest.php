<?php

declare(strict_types=1);

namespace Tests\Unit\Authorization;

use Carbon\Carbon;
use MaaleArna\Arna\Core\Authorization\Models\PlatformAccessAssignment;
use Tests\TestCase as BaseTestCase;

final class PlatformAccessAssignmentTest extends BaseTestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_platform_access_is_not_effective_until_approved(): void
    {
        $assignment = new PlatformAccessAssignment([
            'status' => PlatformAccessAssignment::STATUS_PENDING,
            'approved_by' => null,
            'approval_reference' => null,
        ]);

        self::assertFalse($assignment->isEffective());
    }

    public function test_active_metadata_without_a_consumed_signed_challenge_is_not_effective(): void
    {
        $assignment = new PlatformAccessAssignment([
            'status' => PlatformAccessAssignment::STATUS_ACTIVE,
            'approved_by' => 9,
            'approval_reference' => 'owner-challenge:one-use:abc123',
        ]);

        self::assertFalse($assignment->isEffective());
    }

    public function test_revoked_and_out_of_window_platform_access_is_not_effective(): void
    {
        Carbon::setTestNow('2026-12-18 08:00:00');

        $revoked = new PlatformAccessAssignment([
            'status' => PlatformAccessAssignment::STATUS_REVOKED,
            'approved_by' => 9,
            'approval_reference' => 'owner-challenge:one-use:abc123',
            'revoked_at' => now(),
        ]);
        $future = new PlatformAccessAssignment([
            'status' => PlatformAccessAssignment::STATUS_ACTIVE,
            'approved_by' => 9,
            'approval_reference' => 'owner-challenge:one-use:def456',
            'starts_at' => now()->addMinute(),
        ]);
        $expired = new PlatformAccessAssignment([
            'status' => PlatformAccessAssignment::STATUS_ACTIVE,
            'approved_by' => 9,
            'approval_reference' => 'owner-challenge:one-use:ghi789',
            'ends_at' => now()->subMinute(),
        ]);

        self::assertFalse($revoked->isEffective());
        self::assertFalse($future->isEffective());
        self::assertFalse($expired->isEffective());
    }
}
