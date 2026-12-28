---
status: in-progress
depends: []
specs:
  - specs/behaviors/account-lock.md
  - specs/api/account-lock.md
---

# Plan: Lock an account someone else may be using

## Scope

Accounts taken over by phishing need to be shut out in one step and returned
to their owner safely. Today an administrator can only disable the account,
which gives the owner no way back, or reset its password, which leaves the
attacker's sessions open.

In: the lock, the unlock code and form, the previous-password rule, the audit
trail, the event for connectors, and an administrator page.

Out: a button in SlateAdmin, automatic locking, and a notice to the person or
their guardians.

## Implements

- `specs/behaviors/account-lock.md`
- `specs/api/account-lock.md`

## Approach

- **State in its own tables.** `account_locks` and `account_lock_events`,
  not columns on `people`: person rows are cached across requests, copied to
  `history_people` on every save, and rendered to JSON in many places. Both
  tables are created on first insert, as `login_attempts` is, so there is no
  migration.
- **One choke point.** An event handler for `beforeRecordSave` on `Session`.
  The framework saves the session on every request that resumes one and
  whenever one becomes signed in, `/emergence` requests included.
- **Serialized locking.** Locking takes a named database lock for the
  person, so two administrators cannot open two locks and send two codes.
- **Atomic tries.** One `UPDATE ... SET CodeTries = CodeTries + 1` with the
  limit, the expiry and the hash in its `WHERE`; the code is compared only if
  it changed a row.
- **Previous passwords in one place.** `User::setClearPassword()` throws
  `PreviousPasswordException`, so no caller can miss the rule; the pages that
  set passwords show its message. The silent SHA-1 to bcrypt upgrade in
  `verifyPassword()` skips the check, since it re-saves the same password.
- **Person merge.** Both tables are registered in `MergeRegistry`.

## Validation

- [x] Locking ends sessions, cancels recovery links, emails the advisor, and
      reports each outcome
- [x] A session created while locked is refused, by password and by any other
      path
- [x] Wrong tries stop at 5, also when sent in parallel
- [x] A code works once, expires, and is replaced by a new one
- [x] Previous passwords are refused in both hash kinds, only on accounts
      that have been locked
- [x] A failing event handler or mailer leaves the account locked and is
      reported
- [x] Only administrators can lock, send a code, or unlock
- [x] Lint, Rector, PHPStan, Psalm and PHP-CS-Fixer pass as `quality.yml`
      runs them
- [ ] `quality` and `test-e2e` checks green on the PR

Checked locally in a throwaway container of the projected site with the sample
data: 29 PHPUnit cases (PHPUnit 11, PHP 8.3), the `account-lock` Cypress spec,
and 30 wrong codes sent in parallel over HTTP, of which 5 were counted. The
other `slate.read-write` cases give the same 33 failures with and without this
change.

## Risks / unknowns

- **One more query per signed-in request**, by an indexed column. It is the
  price of never trusting a cached answer.
- **A long history makes setting a password slow** on accounts that have been
  locked: each previous bcrypt hash costs one verification.
- **`EventBus` stops at the first handler that throws** and loses the results
  of the handlers before it.

## Follow-ups

- Framework: run each `EventBus` handler in isolation, or offer a way to.
- SlateAdmin: a lock button in the person's profile.
