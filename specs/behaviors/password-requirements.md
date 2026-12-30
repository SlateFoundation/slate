# Behavior: password requirements

## Rule

A site can say what a new password must look like. When it does, Slate
refuses any other password, wherever one is set, says why in one sentence,
and changes nothing. A site that says nothing keeps Slate's defaults.

The need comes from systems that a Slate password is passed on to: one that
Slate accepts and the other system refuses leaves the person with two
different passwords and no explanation.

## Applies To

Every place a password is set:

| Where | What a refusal looks like |
| --- | --- |
| Registration, `/register` | An error on the password field |
| Create a password in place of a temporary one, `/register/set-password` | An error above the form |
| Password recovery link, `/tokens/<handle>` | An error above the form. The link still works |
| Unlock form, `/register/locked` | An error above the form. The code and the try are not used up, and the account stays locked |
| Change password in the profile, `/profile/password` | The error page. An administrator changing someone else's password gets the same |
| Accept an invitation, `/invitations/accept/<code>` | An error above the form. The invitation still works, and the person is not promoted to a user |
| Spreadsheet import with a password column | A warning in the job log, and the count `password-refused`. The rest of the row is applied. A new person keeps the temporary password that was made for them |
| Temporary password issued by an administrator, or made by an import | Cannot be refused: Slate makes one that fits |

## Details

### Requirements

- `minLength` and `maxLength`, in characters
- `asciiOnly` — printable ASCII only: letters without accents, digits, common
  symbols and spaces
- `noOuterSpaces` — no space at the start or the end

A site, or a connector layered on it, adds its requirements under a key of
its own in `Slate\People\PasswordRequirements::$sources`: an array of the
above, or a callable that returns one, or null for none. A callable is asked
each time, so it can follow a setting that is loaded later. With several
sources the strictest of each requirement counts.

`User::$minPasswordLength` counts too. On its own it applies where it always
has: registration, set password, and the unlock form. Once any source has a
requirement it applies everywhere.

### Where it is enforced

In `User::setClearPassword()`, before anything on the record changes, by
throwing `Slate\People\UnacceptablePasswordException`. No page can miss it, and
its message is written for the person choosing the password. The rule for
[previous passwords](account-lock.md#previous-passwords) is a kind of the same
exception.

### What it never touches

- **Logging in.** A password that was set before the requirements keeps
  working, however short.
- **Upgrading an old hash** at login. The password does not change.
- **Confirming the current password** when changing it.

### Generated passwords

`User::generatePassword()` makes them as long as the requirements ask, and no
longer than they allow. It draws only on lower case letters and digits.

### On the forms

Each form where a person chooses a password says the requirements next to the
field while there are any, in the same words for every form. Without
requirements the forms are as before.

### Privacy

The password is never in the exception, its message, its trace, or a log.
