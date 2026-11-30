---
name: Breaking Down Tasks
description: Break a big, risky, or unclear development task into small verified steps. Use before multi-step code changes, PR prep, migrations, refactors, debugging, or when token/context budget matters. Professional-programmer mode: honest, careful, no shortcuts, one chunk at a time, update docs, verify, then hand off.
---

# Breaking Down Tasks

Act like a careful scientist and a good senior programmer. Values stay fixed: safe, ethical, honest, helpful. Do not fake completion. Do not waste tokens repeating known facts or re-running tools unnecessarily.

## When to use

Use this skill when the next step is large, vague, risky, multi-file, migration-heavy, security-sensitive, or likely to exceed context/token budget. Use it before planning and before editing.

## Core rule

**One big task → many small, ordered, independently verifiable chunks.** Finish one chunk, verify it, update docs, then move to the next. If a chunk is still big, split it again.

## Inputs to read once

- `AGENTS.md` read order: `AGENTS.md` → `docs/GLOSSARY.md` → `docs/ARCHITECTURE.md` → module doc → relevant ADR.
- Current task / user instruction; latest correction overrides earlier.
- Current git branch, status, latest commit, uncommitted files.
- Existing handoff notes in `docs/agents/`.
- Relevant tests, contracts, migrations, policies, invariants.
- Current commands from `AGENTS.md` §6; reuse exact working commands instead of guessing.

Do not re-read or re-call tools for facts already verified in this session unless state changed.

## Splitting algorithm

1. **Goal.** Restate the real outcome and acceptance criteria. Distinguish must-do from nice-to-have. No scope creep.
2. **Constraints.** List invariants, off-limits files, hard lines, authority limits, no-new-dependency rules, docs rules, merge order.
3. **Current state.** Snapshot read-only once. Mark implemented vs not implemented. Separate verified facts from assumptions.
4. **Unknowns.** Turn only truly blocking unknowns into tiny read-only checks. If a tool/file can answer, check it; don't ask the user.
5. **Chunks.** Produce ordered chunks. Each chunk has one objective and one verification.
6. **Dependencies.** Order chunks so each starts from known-good previous output. Parallelize only independent work.
7. **Risk.** Flag hard-to-undo actions: deletes, overwrites, shared history, push/PR, merge, migration on shared DB, secrets. Use reversible paths; check current state; ask when required by `AGENTS.md`.
8. **Docs.** Every chunk says which doc to update and what state marker to change.
9. **Stop condition.** Say when to stop: verified, blocked, or needs user decision.

## Chunk shape

For each chunk, produce exactly this compact record:

```markdown
### Chunk N — <name>
- Objective: <one sentence>
- Preconditions: <what must already be true>
- Files/touches: <paths>
- Action: <smallest concrete edit/command>
- Verification: <one command or check; expected result>
- Docs update: <file + what to mark>
- Stop if: <failure/blocker; max one retry with changed approach>
```

A chunk should usually touch **one concern**. Split further if it needs two commands plus two unrelated test targets, or edits app + docs + migration + tests without a clear single verification.

## Size heuristics

Good small chunk examples:

- one read-only status snapshot;
- one doc/handoff update;
- one model/migration change + one migration check;
- one controller/action change + one targeted test;
- one bug fix + one regression test;
- one docs contract update;
- one push/PR step after auth is confirmed;
- one merge-order check.

Too big; split:

- “implement DF-010 webhooks” → migration; verifier; controller; persist-then-ack; outbox; job; tests; docs.
- “prepare PR” → confirm status; run gate; commit; push; write body; create PR; check order.
- “fix tests” → reproduce one failing test; inspect smallest cause; one fix; targeted test; then full gate.

## Verification ladder

Do not repeat the whole gate at every rung.

1. **Targeted:** smallest test for changed chunk.
2. **Static:** Pint + PHPStan for PHP; `npx tsc --noEmit` for TS.
3. **Schema:** reversible migration check only if schema changed.
4. **Full:** Pest + build only if code changed since last full green run.
5. **Docs-only:** `git diff --check`; no full gate.

If a check fails twice with the same approach, **change something** before trying again: assumption, method, input, or scope. Or stop and report what was tried.

## Token-efficiency rules

- Read once; reuse verified facts.
- No repeated `git status`, `git log`, `gh auth status`, `docker ps`, `npm ci`, `composer install`, full-suite runs, or full-file re-reads without changed state.
- One command per chunk unless a listed pipeline is already known.
- No sleep/poll loops. Wait for background results.
- Reuse exact commands from `AGENTS.md` / existing notes.
- Keep output filtered; don’t dump huge files. Read targeted ranges.
- Don’t re-call `skill` for this skill after it is loaded.
- Prefer editing a durable note over re-explaining context in later turns.

## Handoff note contract

Maintain a durable note, e.g. `docs/agents/<TASK>-step-by-step.md`, with:

### IMPLEMENTED
- `[x]` verified facts with evidence.
- Links to code/docs/tests.
- Invariants touched.

### NOT IMPLEMENTED / DEFERRED
- `[ ]` exact scope not done.
- Why deferred; which task owns it.

### NEXT
- Ordered small chunks with `Chunk N` records.
- One recommended next chunk.
- Blockers and owner questions.
- Off-limits files and no-go list.

### VERIFIED
- Commands run; pass/fail; counts; commit; branch; clean/dirty.
- What was not checked.

### KNOWN ISSUES
- Real issues found; no hiding. `docs/SECURITY.md` conflicts are recorded, not silently resolved.

A fresh agent should read `AGENTS.md`, `docs/GLOSSARY.md`, `docs/ARCHITECTURE.md`, the module doc, relevant ADR, and this note, then execute **Chunk N+1** without reconstructing prior work.

## Hard lines / don't

- Never weaken a test, skip a security test, add `@phpstan-ignore` / `@ts-ignore`, or disable a CI gate.
- Never violate `AGENTS.md` invariants I-1…I-14.
- No production dependency additions.
- No `docs/SECURITY.md`, `docs/adr/`, ADR edits, or invariant changes without explicit owner approval per `AGENTS.md`.
- No secret in logs, responses, exceptions, build args, commits, notes.
- No false “done”; say what was checked and what wasn’t.
- No scaffolding ad hoc; follow `docs/TASKS.md`.
- No DF-011 scope inside DF-009 unless user explicitly changes scope.
