# API: account lock

Implements [`specs/behaviors/account-lock.md`](../behaviors/account-lock.md).

All endpoints answer in HTML, or in JSON with `Accept: application/json` or
`?format=json`. No response ever contains a code or a hash.

## Administrator endpoints

These require an account of level `Administrator`: others get a 403, and a
visitor who is not signed in gets the login prompt. `<handle>` is a username
or a person ID. A person without a user account gets a 400.

Every successful response carries the current state in `data`:

- `personID`, `username`
- `locked` — whether the account is locked now
- `lock` — null when not locked, else:
    - `reason`, `lockedAt`, `lockedBy` (a name and ID)
    - `code` — `status` (`none`, `live`, `expired` or `used-up`), `issuedAt`,
      `expiresAt`, `triesLeft`
- `events` — the audit trail, newest first: `type`, `detail`, `at`, `by`, `ip`

Times are Unix timestamps.

### `GET /people/<handle>/lock`

The state above. The HTML page has the forms for the three actions below, and
is linked from the person's page for administrators.

### `POST /people/<handle>/lock`

Lock the account. Body: `reason`, required. Locking yourself is a 400.

Besides `data`, the response has:

- `alreadyLocked` — true when the account was already locked. Containment ran
  again, and no new code was made.
- `sessionsEnded`, `recoveryLinksCancelled` — counts, or null if the step
  failed
- `email` — `sent` and `message`; null when `alreadyLocked`
- `connectors` — one entry per outcome: `connector`, `success`, `message`
- `warnings` — a sentence for each thing that did not work

`success` is true whenever the account is locked, even with warnings.

### `POST /people/<handle>/lock/code`

Send a new code, replacing the old one. The response has `email` and
`warnings` as above. 400 when the account is not locked.

### `POST /people/<handle>/unlock`

Lift the lock without a code. 400 when the account is not locked.

## Public endpoints

### `GET /register/locked`

The locked screen, with the unlock form.

### `POST /register/locked`

Body: `username`, `code`, `password`, `passwordConfirm`, as a form or as
JSON. Query parameters are ignored, so that a code is never accepted from a
URL.

On success the person is signed in and the response is `success: true`.
Otherwise `success` is false and `error` says why, with status 400. Every
failure of the username or the code gives the same `error`.

A visitor who is already signed in gets a 400.

## Refusals elsewhere

- A request made with, or trying to start, a session for a locked person is
  answered with the locked screen and status 401. In JSON: `success: false`,
  `loginRequired: true`, `accountLocked: true`, `error`.
- A login attempt on a locked account gets the same answer.
- `POST /register/recover` for a locked account gets the recovery page with
  an `error`, and no mail is sent.
