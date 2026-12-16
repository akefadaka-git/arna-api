<?php

declare(strict_types=1);



/*
 * 01. Governance configuration source of truth: config('governance.*').
 * Keep identifiers English; resolve Amharic/English labels from Resources/lang.
 * Frozen vocabularies require a Change Request; env-backed operator values do not.
 */

return [

        // 02. Disabling Governance skips migrations/routes and blocks writes; read-side policies and listeners remain loaded.
    'enabled' => (bool) env('ARNA_GOVERNANCE_ENABLED', true),

        // 03. Route prefix and middleware aliases are configurable; use aliases registered in bootstrap/app.php.
    'routes' => [
        'prefix'     => env('ARNA_GOVERNANCE_ROUTE_PREFIX', 'api/governance'),
        'middleware' => [
            'api',
            'auth:sanctum',
            'tenant.membership',
        ],
    ],

        // 04. Keep governance event emission enabled; material mutations must remain in the Core audit trail.
    'audit' => [
        'emit_events' => (bool) env('ARNA_GOVERNANCE_AUDIT_ENABLED', true),
    ],

        /*
     * 05. Frozen body_type values (VARCHAR, not ENUM): assembly, board, committee,
     * subcommittee, ad_hoc. Individual committees are records of type committee;
     * adding a type requires CR (ADR-GOV-005).
     */
    'body_types' => [
        'assembly',
        'board',
        'committee',
        'subcommittee',
        'ad_hoc',
    ],

        /*
     * 06. Frozen membership_type values: elected, appointed, ex_officio,
     * representative, observer, alternate, acting, temporary.
     * Memberships are independent of RBAC roles and may span bodies and terms.
     */
    'membership_types' => [
        'elected',
        'appointed',
        'ex_officio',
        'representative',
        'observer',
        'alternate',
        'acting',
        'temporary',
    ],

        /*
     * 07. Frozen attendance_status values: invited, present, absent, excused,
     * late, remote. Proxy attendance uses present plus proxy fields; proxy use
     * remains disabled until approved by the by-law.
     */
    'attendance_statuses' => [
        'invited',
        'present',
        'absent',
        'excused',
        'late',
        'remote',
    ],

        /*
     * 08. Meeting lifecycle (forward declaration): scheduled, in_progress,
     * adjourned, completed, cancelled. This vocabulary is entity-specific.
     */
    'meeting_statuses' => [
        'scheduled',
        'in_progress',
        'adjourned',
        'completed',
        'cancelled',
    ],

        /*
     * 09. Minute lifecycle (forward declaration): draft, submitted, approved,
     * rejected. Approved minutes are immutable; corrections create a new version
     * linked through supersedes_id. Approval authority remains a policy decision.
     */
    'minute_approval_statuses' => [
        'draft',
        'submitted',
        'approved',
        'rejected',
    ],

        /*
     * 10. Resolution lifecycle (forward declaration): draft, submitted, adopted,
     * rejected, superseded. Whether decisions are separate legal records remains
     * a business decision (G0 §12 #10).
     */
    'resolution_statuses' => [
        'draft',
        'submitted',
        'adopted',
        'rejected',
        'superseded',
    ],

        /*
     * 11. Frozen action-item statuses: pending, assigned, in_progress, completed,
     * verified, overdue, cancelled. Completion and independent verification are
     * separate; governance.action.verify controls the completed → verified step.
     */
    'action_item_statuses' => [
        'pending',
        'assigned',
        'in_progress',
        'completed',
        'verified',
        'overdue',
        'cancelled',
    ],

        /*
     * 12. Delegation lifecycle (forward declaration): draft, active, expired,
     * revoked. Expired or revoked delegations must never grant authority.
     */
    'delegation_statuses' => [
        'draft',
        'active',
        'expired',
        'revoked',
    ],

        /*
     * 13. Frozen declaration types: conflict_of_interest, related_party, other.
     * Adding a type changes historical meaning and requires a Change Request.
     */
    'declaration_types' => [
        'conflict_of_interest',
        'related_party',
        'other',
    ],

        /*
     * 14. Declaration review lifecycle (forward declaration): pending, in_review,
     * reviewed, escalated. Confidentiality controls access independently of status.
     */
    'declaration_review_statuses' => [
        'pending',
        'in_review',
        'reviewed',
        'escalated',
    ],

        /*
     * 15. Election administration lifecycle (forward declaration): planned,
     * nominating, voting, counting, certified, cancelled. This is not an electronic
     * voting implementation; that capability remains disabled pending a separate CR.
     */
    'election_statuses' => [
        'planned',
        'nominating',
        'voting',
        'counting',
        'certified',
        'cancelled',
    ],

        /*
     * 16. Frozen confidentiality levels, least to most restrictive:
     * public, restricted, confidential, secret. Access requires both RBAC permission
     * and record-level authorization; precise audiences remain a business decision.
     */
    'confidentiality_levels' => [
        'public',
        'restricted',
        'confidential',
        'secret',
    ],

        /*
     * 17. Frozen document categories: meeting_notice, agenda, minutes, resolution,
     * appointment_letter, committee_mandate, election_record, declaration,
     * action_evidence, governance_report. Files remain in Core storage; this table
     * stores links only.
     */
    'document_categories' => [
        'meeting_notice',
        'agenda',
        'minutes',
        'resolution',
        'appointment_letter',
        'committee_mandate',
        'election_record',
        'declaration',
        'action_evidence',
        'governance_report',
    ],

        /*
     * 18. Capability gates: notifications, electronic voting, and ARNA integration
     * remain disabled until their required Core capability or approved Change Request
     * is in place.
     */
    'features' => [
        'notifications_enabled'      => (bool) env('ARNA_GOVERNANCE_NOTIFICATIONS', false),
        'electronic_voting_enabled'  => false,
        'arna_integration_enabled'   => false,
    ],

];