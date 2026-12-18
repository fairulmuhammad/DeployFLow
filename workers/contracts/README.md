# Worker contracts (v1)

Normative JSON Schemas for the control-plane ↔ worker boundary. This
directory is the source of truth for payload shapes; `docs/WORKER-CONTRACTS.md`
explains the semantics. Zipped between the two: any shape change here without
a matching doc change (or vice versa) is an incomplete PR (I-14).

## Layout

- `*.schema.json` — one schema per message (draft 2020-12). Shared fragments
  live in `common.schema.json#/$defs/...`; other schemas reference them with
  relative `$ref`s (e.g. `common.schema.json#/$defs/uuid`) resolved against
  their absolute `$id` bases (`https://deployflow.internal/contracts/...`),
  which both runners map to these local files offline.
- `fixtures/valid/*.json` — payloads that must pass.
- `fixtures/invalid/*.json` — payloads that must fail (shape), plus one
  `stage: "error_codes"` case that passes shape but carries an unknown
  failure code.
- `fixtures/manifest.json` — binds fixture → schema → expectation. Both
  runners below consume this single manifest.
- `bin/validate-fixtures.php` — worker-side stub validator (plain PHP, no
  Laravel), wired into CI.

## Evolution rules (contract v1)

- Changes are **additive only** within v1. Adding an optional field requires
  updating schema + fixtures + both runners in the same PR.
- Removing or renaming a field requires `contract_version: 2` and a migration
  plan (see WORKER-CONTRACTS.md header).
- Object schemas set `additionalProperties: false` (open maps like `env`,
  `metadata`, `labels` are the exception). Control-plane extras are rejected
  rather than silently ignored by older workers.
- Digest pinning is shape-enforced: image references must end in
  `@sha256:<64hex>`; tag-only references fail validation (I-5, SEC-18).
  Cross-field equality (uri digest == `digest` field) is asserted by the
  control-plane harness, not by schema.
- `lease_token` is required on every worker→control-plane callback; lease
  ownership itself is enforced server-side (DF-016/017), not by shape.
- Fixture secret-looking values are always fake. Real secret values only
  ever travel in the §7 config response (`config-response.schema.json`).

## Running the checks

```bash
# Control-plane harness (Pest, runs in CI via `php artisan test`)
php artisan test tests/Unit/Workers/WorkerContractTest.php

# Worker-side stub (also in CI, PHP job)
php workers/contracts/bin/validate-fixtures.php
```

Requires `opis/json-schema` (dev-only Composer dependency, test/CI use).
