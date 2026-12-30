---
status: in-progress
depends: []
specs:
  - specs/behaviors/password-requirements.md
---

# Plan: Let a site say what a new password must look like

## Scope

A connector that passes Slate passwords on to another system needs Slate to
refuse what that system would refuse. Today the minimum length is checked by
three pages, and by no others.

In: configurable requirements, one place that enforces them, a message on
every form, generated passwords that fit.

Out: any requirement by default, strength scoring, lists of common passwords,
expiry, and applying requirements to existing passwords.

## Implements

- `specs/behaviors/password-requirements.md`

## Approach

- **`Slate\People\PasswordRequirements`** collects the sources, checks a
  password, and words the requirements for the forms. `$sources` is keyed so
  that layers add to it without replacing each other, as
  `User::$fallbackUserFinders` is. Callables settle the config load order.
- **One choke point**, `User::setClearPassword()`, which every caller already
  uses. The SHA-1 upgrade in `verifyPassword()` goes through
  `storeClearPassword()` and so is not checked.
- **One exception to catch.** `PreviousPasswordException` becomes a subclass
  of `UnacceptablePasswordException`, so each page has one handler for both.
- **Check before the first side effect** where a page has one before it sets
  the password: accepting an invitation saves the person's new class, and the
  unlock form claims a try.
- **`register/passwordForm` is copied from the skeleton** to add the hint, as
  Slate does with its other `register` templates. The framework's
  `ProfileRequestHandler`, `PasswordToken` and `TokensRequestHandler` need no
  change: Slate already wraps the first, and the last shows the message of
  whatever is thrown and leaves the token unused.

## Validation

- [x] Without requirements every page behaves as before
- [x] Each place in the spec's table refuses, says why, and changes nothing
- [x] An existing short password still logs in, also with an old hash
- [x] Generated passwords fit
- [x] The password is in no message or trace
- [x] Lint, Rector, PHPStan, Psalm and PHP-CS-Fixer pass as `quality.yml`
      runs them
- [x] `quality` and `test-e2e` checks green on the PR
- [ ] `slate.read-write/People/PasswordRequirementsTest.php` passes on a
      composed site

The page handlers and the import were checked locally against stubs of the
framework, and the template tags with its Dwoo. No composed site with
requirements on has been tried.

## Risks / unknowns

- **Code outside this repo** that calls `setClearPassword()` can now get an
  exception. It could already, for accounts that have been locked, and only
  does on sites that set requirements.
- **Requirements are for the whole site**, also for people whose password goes
  nowhere else.
