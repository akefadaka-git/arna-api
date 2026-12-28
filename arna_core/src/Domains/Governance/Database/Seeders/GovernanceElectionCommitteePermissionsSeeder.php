<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Database\Seeders;

use Illuminate\Database\Seeder;
use MaaleArna\Arna\Core\Authorization\Models\Permission;

/**
 * Registers least-privilege election committee permissions.
 *
 * This seeder deliberately does not grant these permissions to roles or users.
 * Assignment is an explicit tenant-governed administrative action.
 */
final class GovernanceElectionCommitteePermissionsSeeder extends Seeder
{
    private const PERMISSIONS = [
        ['slug' => 'governance.election.view', 'name_am' => 'ምርጫዎችን ማየት', 'name_en' => 'View elections'],
        ['slug' => 'governance.election.proxy.view', 'name_am' => 'የምርጫ ውክልና መብቶችን ማየት', 'name_en' => 'View election proxy entitlements'],
        ['slug' => 'governance.election.proxy.manage', 'name_am' => 'የምርጫ ውክልና መብቶችን ማስተዳደር', 'name_en' => 'Manage election proxy entitlements'],
        ['slug' => 'governance.election.ballot.inventory.view', 'name_am' => 'የአካላዊ የምርጫ ቦሎት ክምችትን ማየት', 'name_en' => 'View physical ballot inventory'],
        ['slug' => 'governance.election.ballot.inventory.manage', 'name_am' => 'የአካላዊ የምርጫ ቦሎት ክምችትን መመዝገብ', 'name_en' => 'Allocate physical ballot inventory'],
        ['slug' => 'governance.election.ballot.custody.manage', 'name_am' => 'የአካላዊ ቦሎት የጥበቃ ሰንሰለትን ማስተዳደር', 'name_en' => 'Manage physical ballot custody'],
        ['slug' => 'governance.election.entitlement.manage', 'name_am' => 'የምርጫ የድምፅ መብት መያዣዎችን ማስተዳደር', 'name_en' => 'Manage election entitlement claims'],
        ['slug' => 'governance.election.manage', 'name_am' => 'ምርጫዎችን ማስተዳደር', 'name_en' => 'Manage elections'],
        ['slug' => 'governance.election.authority.review', 'name_am' => 'የምርጫ ሥልጣን ማስረጃን መገምገም', 'name_en' => 'Review election authority evidence'],
        ['slug' => 'governance.election.authority.verify', 'name_am' => 'የምርጫ ሥልጣንን ማረጋገጥ', 'name_en' => 'Verify election authority'],
        ['slug' => 'governance.election.committee.administer', 'name_am' => 'የምርጫ ኮሚቴ አስተዳዳሪዎችን መመደብ', 'name_en' => 'Administer election committee authorities'],
        ['slug' => 'governance.election.committee.view', 'name_am' => 'የምርጫ ኮሚቴን ማየት', 'name_en' => 'View election committee'],
        ['slug' => 'governance.election.committee.appoint', 'name_am' => 'የምርጫ ኮሚቴ አባላትን መመደብ', 'name_en' => 'Appoint election committee members'],
        ['slug' => 'governance.election.committee.revoke', 'name_am' => 'የምርጫ ኮሚቴ ሹመትን መሻር', 'name_en' => 'Revoke election committee appointments'],
        ['slug' => 'governance.election.committee.conflict.declare', 'name_am' => 'የጥቅም ግጭትን ማሳወቅ', 'name_en' => 'Declare committee conflicts of interest'],
        ['slug' => 'governance.election.committee.decide', 'name_am' => 'የኮሚቴ ጉዳዮችን መወሰን', 'name_en' => 'Record committee decisions'],
        ['slug' => 'governance.election.committee.audit.view', 'name_am' => 'የኮሚቴ የደህንነት ኦዲትን ማየት', 'name_en' => 'View committee security audit'],
        ['slug' => 'governance.election.certification.view', 'name_am' => 'የምርጫ ማረጋገጫን ማየት', 'name_en' => 'View election certification'],
        ['slug' => 'governance.election.certification.prepare', 'name_am' => 'የምርጫ ማረጋገጫ ማስረጃን ማዘጋጀት', 'name_en' => 'Prepare election certification evidence'],
        ['slug' => 'governance.election.certification.decide', 'name_am' => 'የምርጫ ማረጋገጫ ውሳኔ መመዝገብ', 'name_en' => 'Decide election certification'],
        ['slug' => 'governance.election.certification.verify', 'name_am' => 'የምርጫ ማረጋገጫን በተናጠል ማረጋገጥ', 'name_en' => 'Independently verify election certification'],
        ['slug' => 'governance.election.ratification.prepare', 'name_am' => 'የምርጫ ማጽደቅ ማስረጃን ማዘጋጀት', 'name_en' => 'Prepare election ratification evidence'],
        ['slug' => 'governance.election.ratification.view', 'name_am' => 'የምርጫ ማጽደቅን ማየት', 'name_en' => 'View election ratification'],
        ['slug' => 'governance.election.ratification.decide', 'name_am' => 'የምርጫ ማጽደቅ ውሳኔ መመዝገብ', 'name_en' => 'Record election ratification decision'],
    ];

    public function run(): void
    {
        foreach (self::PERMISSIONS as $permission) {
            Permission::updateOrCreate(
                ['slug' => $permission['slug']],
                [
                    'name_am' => $permission['name_am'],
                    'name_en' => $permission['name_en'],
                    'description_am' => $permission['name_am'],
                    'description_en' => $permission['name_en'],
                    'category' => 'governance',
                    'scope' => 'tenant',
                    'tenant_id' => null,
                    'application_id' => null,
                    'is_active' => true,
                    'is_system' => true,
                ]
            );
        }

        $this->command?->info('Election committee permissions seeded: ' . count(self::PERMISSIONS) . ' entries; no role grants changed.');
    }
}
