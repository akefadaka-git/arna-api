<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Domains\Governance\Services;

final class GovernanceElectionRoutePermissionInventory
{
    /** @var array<string, string> */
    private const ROUTE_PERMISSIONS = [
        'elections.committee.admins.store' => 'governance.election.committee.administer',
        'elections.committee.admins.revoke' => 'governance.election.committee.administer',
        'elections.committee.conflicts.store' => 'governance.election.committee.conflict.declare',
        'elections.committee.security-events.index' => 'governance.election.committee.audit.view',
        'elections.authority-evidence.index' => 'governance.election.view',
        'elections.authority-evidence.store' => 'governance.election.manage',
        'elections.authority-evidence.review' => 'governance.election.authority.review',
        'elections.authority-evidence.verify' => 'governance.election.authority.verify',
        'elections.committee.members.index' => 'governance.election.committee.view',
        'elections.committee.members.store' => 'governance.election.committee.appoint',
        'elections.committee.members.revoke' => 'governance.election.committee.revoke',
        'elections.voter-registers.index' => 'governance.election.register.view',
        'elections.voter-registers.store' => 'governance.election.register.prepare',
        'elections.voter-registers.show' => 'governance.election.register.view',
        'elections.voter-registers.reconcile' => 'governance.election.register.reconcile',
        'elections.nomination-window.show' => 'governance.election.view',
        'elections.nomination-window.configure' => 'governance.election.manage',
        'elections.nomination-window.open' => 'governance.election.manage',
        'elections.nomination-window.close' => 'governance.election.manage',
        'elections.my-candidacies.index' => 'governance.election.candidate.self-service',
        'elections.nomination-form.context' => 'governance.election.candidate.nominate',
        'elections.nomination-candidates.search' => 'governance.election.candidate.nominate',
        'elections.nomination-shareholders.search' => 'governance.election.candidate.nominate',
        'elections.nominations.store' => 'governance.election.candidate.nominate',
        'elections.nominations.committee-status.update' => 'governance.election.committee.decide',
        'elections.nominations.correct' => 'governance.election.candidate.nominate',
        'elections.nominations.withdraw' => 'governance.election.candidate.nominate',
        'elections.candidates.index' => 'governance.election.view',
        'elections.candidates.consent' => 'governance.election.candidate.self-service',
        'elections.candidates.declarations' => 'governance.election.candidate.self-service',
        'elections.candidates.evidence' => 'governance.election.candidate.evidence.attach',
        'elections.candidates.evidence.review' => 'governance.election.candidate.evidence.review',
        'elections.candidates.eligibility-decision' => 'governance.election.committee.decide',
        'elections.my-candidate-cases.index' => 'governance.election.candidate.self-service',
        'elections.candidate-cases.index' => 'governance.election.committee.decide',
        'elections.candidate-case-windows.mine' => 'governance.election.candidate.self-service',
        'elections.candidate-case-windows.configure' => 'governance.election.manage',
        'elections.candidate-case-windows.transition' => 'governance.election.manage',
        'elections.candidates.objections.store' => 'governance.election.candidate.self-service',
        'elections.candidates.appeals.store' => 'governance.election.candidate.self-service',
        'elections.candidate-cases.review' => 'governance.election.committee.decide',
        'elections.candidate-cases.decision' => 'governance.election.committee.decide',
    ];

    /** @return array<string, string> */
    public static function routePermissions(): array
    {
        return self::ROUTE_PERMISSIONS;
    }

    public static function suffixForRouteName(string $routeName): ?string
    {
        $matched = null;
        foreach (array_keys(self::ROUTE_PERMISSIONS) as $suffix) {
            if (str_ends_with($routeName, $suffix)) {
                if ($matched !== null) {
                    return null;
                }
                $matched = $suffix;
            }
        }

        return $matched;
    }
}
