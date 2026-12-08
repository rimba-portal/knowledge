# Rimba Knowledge

`rimba/knowledge` is a Laravel 13 / Filament 5 add-on for the existing Rimba application. It combines controlled documents, revision-bound learning materials, courses, question banks and qualification testing without duplicating Rimba's organization, authorization or approval engines.

## Architecture boundaries

- **Asas/Base:** shared `BitesServiceProvider`, merged `bites` configuration, views, icons and model discovery.
- **Pihak/Organization:** `OrgUnit` is the accountable owner; optional `OrgTeam` is the operational manager.
- **Boleh/Can:** permissions are discovered from `Http\\UI\\Staff` and `Http\\UI\\Team`; there is no hard-coded `hasRole('tactician')` check.
- **Pinta/Request:** `DocumentRevision` uses Rimba's `HasWorkflows` concern. Knowledge emits `DocumentRevisionSubmitted`; the host/Pinta listener starts the configured workflow and may return/store `workflow_run_id` through a custom `DocumentRevisionApprovalGateway`.
- **MESA/MES:** only UUID contracts are exported. MES does not read Knowledge's internal bigint organization/staff keys.

## Requirements

- PHP `^8.3`
- Laravel `^13.0`
- Filament `^5.0`
- Existing Rimba Asas, Boleh, Jawat, Orang, Picture Database, Pihak and Pinta packages
- Existing `org_units`, `org_teams` and `staff` tables as documented by the Rimba packages
- `staff.uuid` available for MES qualification-result synchronization

## Installation

```bash
composer require rimba/knowledge
php artisan migrate
php artisan rimba:lock-sync
```

Laravel package discovery registers `Rimba\\Knowledge\\KnowledgeServiceProvider`. If package discovery is disabled, register it with the other Rimba providers.

The attachment migration deletes existing `kn_document_files` and `kn_document_links` rows without transferring them. Back up any needed data before upgrading; rolling back recreates empty tables. Uploaded files on disk are not deleted. Draft or rejected revisions can be assigned a file or URL again; for published revisions, create and publish a new revision with its content.

The question-bank migration embeds existing questions and answer options in each bank, preserving their IDs and existing attempt snapshots. Back up the database before upgrading: the migration cannot be rolled back; restore the backup instead.

The host panel providers should discover resources from:

```php
Rimba\\Knowledge\\Http\\UI\\Staff
Rimba\\Knowledge\\Http\\UI\\Team
```

Use Boleh to grant Staff read/take permissions and Team management permissions to the scoped roles, including the OrgTeam `tactician` role. Knowledge intentionally does not bypass Boleh with direct role-name checks.

## Pinta approval integration

The default gateway dispatches `DocumentRevisionSubmitted`. Bind `DocumentRevisionApprovalGateway` in the host if workflow creation is synchronous, or listen for the event and start a Pinta workflow whose subject is the `DocumentRevision`. On approval, call `ApplyDocumentRevisionDecision::approve()`, then `PublishDocumentRevision::handle()` when the revision should become effective.

Knowledge stores no approval rows of its own. Pinta/Packstub owns workflow definitions, versions, runs, steps, waits and approval audit.

## Qualification flow

1. Create a document and its revision.
2. Attach one file or specify an HTTP(S) URL.
3. Submit through Pinta, approve, and publish the exact revision.
4. Create a question bank for that revision; use the nested repeaters to add questions and answer options, optionally selecting a picture for each question; activate the bank.
5. Create an active qualification test and attach revision-specific materials.
6. Staff starts a quiz. The package randomly selects questions within each material's limit and freezes question, picture reference, option, answer-key, points and passing-score snapshots. Pictures are served from the Picture Database disk and must remain available there.
7. Submission is graded by exact option-set match. The attempt keeps its immutable audit snapshot.
8. A passed attempt can be projected as `QualificationTestResult` and personnel capability data for MES.

An optional minimum retry score requires every preceding attempt to have been submitted at or above that score before another can start. The existing attempt limit still applies. Leave the minimum unset to retain the previous retry behavior.

## Certification foundation

An active `CertificationScheme` has ordered mandatory or optional requirements. Phase 1 evaluates completed course assignments and submitted, passed, unexpired qualification attempts. Set a qualification requirement's `configuration.minimum_score` to require a higher score. Unknown mandatory requirement types are configuration errors; competency-evidence records and definitions are not yet evaluated for issuance. Such schemes cannot issue certificates.

Use `IssueStaffCertification` to issue a certification after requirements are met. It records the requirement configuration and evidence references at issuance; it does not grant manufacturing authorization. The caller must authorize issuance and verify the staff member's actual role and scope: the action checks only that supplied values match the scheme. Scheme job roles use Jawat's `job_roles` IDs, while operational scopes are external type/UUID pairs. A certification is current only during its effective period and while its status is `certified`. Renewal workflows, evidence/OJT requirements, and MESA projection are later phases.

Schemes may use a positive `validity_value` and `validity_unit` of `days`, `months`, or `years`; month and year intervals use calendar arithmetic without overflowing the end of a month. When unset, the existing `validity_days` remains supported. The validity rule and configured competency level are frozen on issuance. Level 0 is not issuable.

Competency evidence can be submitted and verified through `VerifyCompetencyEvidence`, or voided with `VoidCompetencyEvidence`; the caller must authorize these actions. Changes to evidence, items, and approvals must be made in a database transaction so verification can lock the evidence record. Verified data is retained in an immutable snapshot. The current validator covers configured counts, approvals, briefing dates, OJT buddy attestations, and LAQ outcomes, but it does not yet connect evidence to certification issuance or automatically schedule corrective work.

`ActivateWorkAuthorization` separately authorizes a current certificate for its exact scope when the issued policy snapshot has an `independent_work_minimum_level` of at least 2 and the holder meets it. Configure that value in the scheme's metadata before issuing the certificate; legacy certificates without a policy snapshot cannot activate authorization. Suspension, decertification and explicit expiry actions suspend active authorizations and emit `WorkAuthorizationChanged` after commit. Consumers must also honor the payload's expiry and certificate state.

`ProcessCompetencyTrigger` can suspend certification and create open follow-up tasks for long absence, critical misoperation, overdue recertification and a failed recertification test. Long absence requires a positive `long_absence_threshold_days` in scheme metadata; the R22 example uses 30 or more consecutive days. These tasks do not yet create learning assignments. Automatic expiry jobs, transfer and cross-training triggers, reinstatement, external integration, and management policies are not yet implemented. Callers must authorize all actions.

The numbered example catalogue files in the host's `database/seeds` can be loaded with `php artisan rimba:seed-json` after migrations and after creating the referenced `org_units.code` (`ATM`). The examples use placeholder URLs and scope UUIDs and must be reviewed before operational use. The seeder processes files in filename order, with one transaction per file; failures roll back that file, not previously committed files. No staff evidence, certificates or authorizations are created. The catalogue alone does not implement the complete PG-00154 workflow or establish compliance.

## MES payloads

```bash
php artisan knowledge:mes-payload qualification-test <qualification-test-uuid>
php artisan knowledge:mes-payload qualification-result <attempt-uuid>
php artisan knowledge:mes-payload work-document-reference <revision-uuid> --work-record=<mes-work-record-uuid>
```

Mappings are documented in `docs/MES-INTEGRATION.md`.

## Validation

```bash
composer install
composer lint
composer test
php tools/validate-package.php
php artisan migrate:fresh
php artisan rimba:lock-check
```

See `docs/ARCHITECTURE.md`, `docs/DATABASE.md`, `docs/PINTA-INTEGRATION.md`, and `docs/VALIDATION.md`.
