<?php

declare(strict_types=1);

namespace MaaleArna\Arna\Core\Calendar\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use MaaleArna\Arna\Core\Auth\Models\User;
use MaaleArna\Arna\Core\Domains\People\Models\Person;
use MaaleArna\Arna\Core\Domains\Task\Models\Task;
use MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationAssignment;
use MaaleArna\Arna\Core\Domains\Organization\Policies\OrganizationAssignmentPolicy;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceAppointment;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceBody;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceMembership;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceMeeting;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernancePosition;
use MaaleArna\Arna\Core\Domains\Governance\Models\GovernanceTerm;
use MaaleArna\Arna\Core\Domains\Organization\Models\OrganizationUnit;
use MaaleArna\Arna\Core\Domains\Organization\Policies\OrganizationUnitPolicy;
use MaaleArna\Arna\Core\Domains\Finance\Models\AccountingPeriod;
use MaaleArna\Arna\Core\Domains\Finance\Models\JournalEntry;
use MaaleArna\Arna\Core\Domains\Finance\Models\LedgerAccount;
use MaaleArna\Arna\Core\Domains\Finance\Models\LegalEntity;
use MaaleArna\Arna\Core\Domains\Loan\Models\Loan;
use MaaleArna\Arna\Core\Domains\Loan\Models\LoanCollateral;
use MaaleArna\Arna\Core\Domains\Loan\Models\LoanProduct;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareCertificate;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareClass;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\ShareHolding;
use MaaleArna\Arna\Core\Domains\Shareholder\Models\Shareholder;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Obligation;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Payment;
use MaaleArna\Arna\Core\Domains\Wallet\Models\Wallet;
use MaaleArna\Arna\Core\Tenancy\Services\TenantContextService;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Resolves Calendar references only through an explicit model allowlist and
 * the owning domain's registered Laravel policy. Calendar never grants
 * access to a linked aggregate and never resolves arbitrary class names.
 */
final class CalendarDomainResourceAuthorizer
{
    public function __construct(private readonly TenantContextService $tenantContext)
    {
    }

    /** @var array<string, class-string<Model>> */
    private const MODELS = [
        'governance:appointment' => GovernanceAppointment::class,
        'governance:body' => GovernanceBody::class,
        'governance:membership' => GovernanceMembership::class,
        'governance:meeting' => GovernanceMeeting::class,
        'governance:position' => GovernancePosition::class,
        'governance:term' => GovernanceTerm::class,
        'people:person' => Person::class,
        'task:task' => Task::class,
        'organization:unit' => OrganizationUnit::class,
        'organization:assignment' => OrganizationAssignment::class,
        'finance:accounting_period' => AccountingPeriod::class,
        'finance:journal_entry' => JournalEntry::class,
        'finance:ledger_account' => LedgerAccount::class,
        'finance:legal_entity' => LegalEntity::class,
        'loan:loan' => Loan::class,
        'loan:product' => LoanProduct::class,
        'loan:collateral' => LoanCollateral::class,
        'shareholder:shareholder' => Shareholder::class,
        'shareholder:share_holding' => ShareHolding::class,
        'shareholder:share_certificate' => ShareCertificate::class,
        'shareholder:share_class' => ShareClass::class,
        'wallet:wallet' => Wallet::class,
        'wallet:obligation' => Obligation::class,
        'wallet:payment' => Payment::class,
    ];

    public function resolveAndAuthorize(User $actor, int|string $tenantId, string $domain, string $resourceType, string $resourceId): Model
    {
        // Every owning-domain policy resolves permission scope from the active
        // tenant context. Do not authorize a resource loaded for a caller-supplied
        // tenant while the canonical policy is evaluating another tenant.
        $contextTenantId = $this->tenantContext->getTenantId();
        if ($contextTenantId === null || (string) $contextTenantId !== (string) $tenantId) {
            throw new NotFoundHttpException('Linked domain resource not found.');
        }

        $modelClass = self::MODELS[$domain.':'.$resourceType] ?? null;
        if ($modelClass === null || !class_exists($modelClass)) {
            throw new NotFoundHttpException('Linked domain resource not found.');
        }

        $query = $modelClass::query()->whereKey($resourceId);
        if ($modelClass === Person::class) {
            $query->where('status', 'active')
                ->whereHas('tenantAccesses', fn ($access) => $access
                    ->where('tenant_id', $tenantId)->where('status', 'active'));
        } else {
            $query->where('tenant_id', $tenantId);
        }
        $resource = $query->first();

        if (!$resource) {
            throw new NotFoundHttpException('Linked domain resource not found.');
        }

        if ($resource instanceof OrganizationAssignment) {
            if (!app(OrganizationAssignmentPolicy::class)->viewAny($actor)) {
                throw new AuthorizationException('The linked organization assignment is not visible to this user.');
            }
        } elseif ($resource instanceof OrganizationUnit) {
            if (!app(OrganizationUnitPolicy::class)->view($actor, $resource)) {
                throw new AuthorizationException('The linked organization unit is not visible to this user.');
            }
        } elseif ($resource instanceof GovernanceMeeting) {
            // Governance owns meeting visibility. Calendar links must use the
            // same tenant-scoped permission as the Governance meeting index;
            // a Calendar event never grants access to a private meeting.
            if (!$actor->hasPermission('governance.meeting.view', (int) $tenantId)) {
                throw new AuthorizationException('The linked governance meeting is not visible to this user.');
            }
        } else {
            if (Gate::getPolicyFor($resource) === null) {
                throw new NotFoundHttpException('Linked domain resource not found.');
            }
            Gate::forUser($actor)->authorize('view', $resource);
        }

        return $resource;
    }

    public function canView(User $actor, int|string $tenantId, string $domain, string $resourceType, string $resourceId): bool
    {
        try {
            $this->resolveAndAuthorize($actor, $tenantId, $domain, $resourceType, $resourceId);
            return true;
        } catch (AuthorizationException|NotFoundHttpException) {
            return false;
        }
    }
}
