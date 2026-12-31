# Behavior: account lock

## Rule

When someone else may be using a person's account, an administrator can lock
it in one step. The lock ends every session the person has, refuses every new
one however it is made, and turns off password recovery by email. The person
gets back in with a one-time code their advisor gives them in person or by
phone, and must choose a password the account has never had.

The code goes to the advisor because an attacker may hold the person's
password, their email account and their single sign-on account at once. The
advisor knows the person and can hand the code over outside all three.

## Applies To

- The lock endpoints under `/people/<handle>` and the unlock form at
  `/register/locked`: [`specs/api/account-lock.md`](../api/account-lock.md).
- Every request that carries a session, and every way of starting one:
  password login, single sign-on, session tokens, invitations.
- Password recovery at `/register/recover` and recovery links under
  `/tokens`.
- Every place a password is set: profile, recovery link, set-password page,
  temporary password, invitation, and spreadsheet import.

## Details

### Locking

Only administrators can lock an account, and a reason is required. Only a
person with a user account can be locked. Administrators cannot lock
themselves, because they could not undo it.

The lock is recorded first, so nothing that fails afterwards leaves the
account open. Then, in order:

1. Every session of the person is deleted. Waiting for sessions to time out
   is not enough: a site can turn the timeout off and keep cookies for a
   year.
2. Every unused password recovery link of the person is expired.
3. A code is made and emailed (see [The code](#the-code) and
   [The email](#the-email)).
4. The `accountLocked` event fires (see [Connectors](#connectors)).

Each step's failure is reported in the response and none of them undoes the
lock.

Locking an account that is already locked runs steps 1, 2 and 4 again, and
is recorded. It keeps the first lock's reason and code, so repeating a
request cannot invalidate a code the advisor has already handed over.

### While locked

- **No session works.** The check runs whenever a session is saved, which
  the framework does on every request that resumes a session and every time
  one becomes signed in. So it does not matter which path made the session or
  when. A refused session is deleted, its cookie is cleared, and the request
  gets the locked screen.
- **The check is never answered from a cache.** Person records are cached
  across requests, so the lock is kept in its own table and read from the
  database each time. If it cannot be read, the request fails.
- **No password works**, including over HTTP basic authentication.
- **Recovery by email is refused**, and links issued earlier do not work.
- **Setting a password does not lift the lock.** An administrator can still
  issue a temporary password, but it cannot be used until the lock is lifted.
- **An invitation cannot be accepted** by a locked person.

### The locked screen

A login attempt on a locked account shows the locked screen whatever password
was typed, because an attacker may have changed the password and the real
person must still find out what to do. The screen says that the account was
locked because of suspicious activity, tells the person to see their advisor
for a 6 digit code, and has the form that accepts it. Login attempts on a
locked account count toward the login throttle like any failed attempt.

**What this reveals, and is accepted:** anyone who types a username learns
that the account exists and that it is locked, without knowing the password.
The recovery page already says whether a username exists. Learning that an
account is locked tells an attacker only that they have been noticed, which
the end of their session tells them anyway. An account that is disabled gets
the ordinary "incorrect" answer, locked or not.

The unlock form itself reveals nothing: an unknown username, an account that
is not locked, a wrong code, an expired code and a used-up code all get the
same answer.

### The code

- 6 digits from a cryptographic random source.
- Stored only as a password hash, on the lock.
- Works once, and only for the lock it was made for.
- Expires after 7 days (`AccountLocker::$codeLifetime`, in seconds).
- Dies after 5 wrong tries (`AccountLocker::$maxCodeTries`). A try is
  claimed in the database, in one conditional update, before the code is
  compared, so requests sent in parallel cannot get more than 5 comparisons.
  A try with the right code whose new password is refused is given back.
- An administrator can send a new code at any time while the account is
  locked. It replaces the old one, with a full set of tries.
- It is stored only once the mailer has accepted the email. When the email
  fails, the new code opens nothing and an earlier code keeps working.
- It appears only in the email. It is never in a response, a log, the audit
  trail or a URL. The unlock form accepts it only in a POST body.

**Accepted:** someone who knows the username of a locked account can use up
its 5 tries and so kill the code. The account stays locked, and an
administrator sends another. A deployment should also rate limit
`/register/locked` at its edge (load balancer or web application firewall),
as it should the login page.

### The email

The email goes to the person's advisor, at their primary email. It says whose
account was locked, when, by whom and why, gives the code and when it
expires, and says to give the code in person or by phone, and never by
replying to an email from the person's account.

When there is no advisor who can receive it, it goes to
`AccountLocker::$fallbackRecipients` instead, a list of addresses that is
empty by default. That covers a person with no advisor, and an advisor who
has no email, whose account is disabled, or whose account is itself locked.

When there is no recipient, or the mail cannot be sent, the lock holds and
the response says that no email went out.

**Known gap:** some of the framework's mailers log a failed delivery with the
arguments of the call, which include the body of the email. The code in it
opens nothing, because it was never stored.

### Getting back in

The person enters their username, the code, and a new password twice, in one
form. The lock lifts only when the new password has been saved. Then any
remaining sessions and recovery links are cleared again, and the person is
signed in.

If the new password is refused or cannot be saved, the account stays locked
and the code stays usable.

### Previous passwords

Once an account has been locked, and for good, its password cannot be set to
one it has had before. This holds wherever a password is set and whoever sets
it. Previous passwords are:

- the current password
- every distinct password in the person's history, whether hashed with bcrypt
  or with the older SHA-1
- the password the account had at each lock, for accounts whose password was
  written by something that keeps no history

Accounts that have never been locked are unaffected.

### Unlocking without a code

An administrator can lift a lock without a code. The password is left as it
is, so this is for a lock made by mistake. If an attacker knew the password,
they still do.

### Audit trail

Each lock, repeated lock, code sent, code that could not be sent, wrong try,
and unlock is recorded with who did it, when, and from which address. Tries
are recorded only while a code is live, so guessing cannot fill the table.
The trail is shown to administrators on the lock page. It never holds a code
or a hash.

### Connectors

Locking fires the event `accountLocked` in the context `Slate/People`, so
that a connector can end the person's sessions in another system. Its payload
is `Person`, `reason`, `LockedBy` and `repeated`; it never holds the code.

A handler returns nothing when it has nothing to do, or an array:

- `connector` — a name to show
- `success` — whether it worked
- `message` — one sentence for the administrator

The response lists the outcomes. A handler that throws does not undo the
lock; the response says that it failed. The framework stops at the first
handler that throws, so a handler should report its own failures by returning
them.

### Merging people

Locks and their audit trail follow a person when two records are merged, so
merging a locked record into another locks the surviving one.
