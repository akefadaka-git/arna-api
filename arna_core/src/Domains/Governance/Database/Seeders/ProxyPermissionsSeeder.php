<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Database\Seeders;

use Illuminate\Database\Seeder;
use MaaleArna\Arna\Core\Authorization\Models\Permission;

/**
 * Registers the least-privilege proxy permission vocabulary.
 *
 * This seeder deliberately creates permission definitions only. It does not
 * grant them to roles or users; corporate authority must be granted through
 * an explicitly approved authorization process.
 */
final class ProxyPermissionsSeeder extends Seeder
{
    private const PERMISSIONS = [
        'governance.proxy.view' => ['View all proxy authorizations', 'ሁሉንም የውክልና ፈቃዶች ማየት'],
        'governance.proxy.view_own' => ['View own proxy authorizations', 'የራስን ውክልና ፈቃዶች ማየት'],
        'governance.proxy.create_own' => ['Create own proxy authorization', 'የራስን ውክልና ፈቃድ መፍጠር'],
        'governance.proxy.update_own' => ['Update own draft proxy authorization', 'የራስን ረቂቅ ውክልና ፈቃድ ማሻሻል'],
        'governance.proxy.submit' => ['Submit proxy authorization', 'የውክልና ፈቃድ ማስገባት'],
        'governance.proxy.verify_identity' => ['Verify proxy identity', 'የውክልና ተወካይ ማንነት ማረጋገጥ'],
        'governance.proxy.verify_document' => ['Verify proxy documents', 'የውክልና ሰነዶችን ማረጋገጥ'],
        'governance.proxy.review' => ['Review proxy authorization', 'የውክልና ፈቃድን መገምገም'],
        'governance.proxy.approve' => ['Approve proxy authorization', 'የውክልና ፈቃድን ማጽደቅ'],
        'governance.proxy.reject' => ['Reject proxy authorization', 'የውክልና ፈቃድን ውድቅ ማድረግ'],
        'governance.proxy.suspend' => ['Suspend proxy authorization', 'የውክልና ፈቃድን ማገድ'],
        'governance.proxy.revoke' => ['Revoke proxy authorization', 'የውክልና ፈቃድን መሰረዝ'],
        'governance.proxy.audit.view' => ['View proxy audit history', 'የውክልና ኦዲት ታሪክን ማየት'],
        'governance.election.proxy.view' => ['View election proxy entitlement claims', 'የምርጫ ውክልና መብቶችን ማየት'],
        'governance.election.proxy.manage' => ['Reserve election proxy entitlement', 'የምርጫ ውክልና መብትን መያዝ'],
        'governance.election.entitlement.manage' => ['Reserve personal or physical election entitlement', 'የግል ወይም አካላዊ የምርጫ መብትን መያዝ'],
    ];

    public function run(): void
    {
        foreach (self::PERMISSIONS as $slug => [$nameEn, $nameAm]) {
            Permission::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name_am' => $nameAm,
                    'name_en' => $nameEn,
                    'description_am' => $nameAm,
                    'description_en' => $nameEn,
                    'category' => 'governance',
                    'scope' => 'tenant',
                    'tenant_id' => null,
                    'application_id' => null,
                    'is_active' => true,
                    'is_system' => true,
                ],
            );
        }
    }
}
