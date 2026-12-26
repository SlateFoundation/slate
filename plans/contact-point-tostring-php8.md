---
status: done
depends: []
specs: []
pr: 416
---

# Plan: A contact point always casts to a string

## Scope

On PHP 8, `__toString()` must return a string. `AbstractPoint::__toString()`
returns `toString()`, and the subclasses return `null` from `toString()` when a
point holds no data (`Email`, `Phone` and `Link` return their single property,
which stays unset when the stored `Data` is empty). Casting such a point throws
`TypeError: ...AbstractPoint::__toString(): Return value must be of type string,
null returned`. A site on PHP 8.3 hit this on the SAML2 IdP login
(`IdentityConsumerTrait::getSAMLAttributes()` reads `$Person->Email`, which
casts `PrimaryEmail`) for people whose primary email point has an empty
`Data`, so they could not sign in to other systems through it.

In: `AbstractPoint::__toString()` casts `toString()` to a string, so a point
with no data casts to `''`; tests. Out: `toString()` itself (its `null` stays
visible through the `String` dynamic field), `Person` accessors, the SAML2
connector, and cleaning up the empty records.

## Implements

No spec: legacy behavior, made total. On PHP 5 the engine already turned a
non-string `__toString()` result into `''` (and raised `E_RECOVERABLE_ERROR`);
PHP 8 throws instead. This restores the `''` value without the error.

## Approach

- `AbstractPoint::__toString()` returns `(string) $this->toString()`. Every
  cast site goes through it: `Person` `Email` / `Phone` / `EmailRecipient`,
  templates, `sprintf('%s', ...)`, string concatenation.
- No explicit `: string` return type (Rector's `StringableForToStringRector`
  is skipped on purpose; see `rector.php`). PHP 8 implies it anyway.
- A person with **no** primary email is unchanged: `$Person->Email` is
  `null` and the SAML2 attribute goes out as `xsi:nil`. A person whose
  primary email point is empty now gets `''` for `Email`, the value the cast
  produced on PHP 5.

## Validation

- [x] Read-only PHPUnit cases written: an `Email`, `Phone` and `Link` built
      from a record with empty `Data` cast to `''` (and `toString()` stays
      `null`). The legacy suite needs a composed site to run and CI does not
      run it; the repro below exercises the same code on PHP 8.3
- [x] Standalone repro on `php:8.3-cli`: throws the `TypeError` before the
      change, prints `string(0) ""` after
- [x] `php -l`, Rector dry-run, PHPStan and PHP-CS-Fixer pass on PHP 8.3
