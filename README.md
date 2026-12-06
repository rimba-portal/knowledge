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

## Certification foundation

An active `CertificationScheme` has ordered mandatory or optional requirements. Phase 1 evaluates completed course assignments and submitted, passed, unexpired qualification attempts. Set a qualification requirement's `configuration.minimum_score` to require a higher score. Other requirement types are not yet evaluated and cannot satisfy mandatory requirements.

Use `IssueStaffCertification` to issue a certification after requirements are met. It records the requirement configuration and evidence references at issuance; it does not grant manufacturing authorization. The caller must authorize issuance and verify the staff member's actual role and scope: the action checks only that supplied values match the scheme. Scheme job roles use Jawat's `job_roles` IDs, while operational scopes are external type/UUID pairs. A certification is current only during its effective period and while its status is `certified`. Renewal workflows, evidence/OJT requirements, and MESA projection are later phases.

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
