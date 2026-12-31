---
status: in-progress
depends: []
specs:
  - specs/behaviors/people-search-email.md
upstream-specs:
  - skeleton-v3:php-config/SearchRequestHandler.config.d/people.php
---

# Plan: Find people by email address

## Scope

A school asked to find people by email address. Typing an address into
either people search finds nobody today: neither the SlateAdmin people
search nor the site search looks at contact points.

In:

- an `Email` search condition on `Emergence\People\Person`, for bare terms
  and the `email:` qualifier
- an email field on the site search's people results
- both limited to staff and above

Out: matching phone numbers or other contact points, and changes to the
SlateAdmin advanced search form.

## Implements

- `specs/behaviors/people-search-email.md`

## Approach

- **SlateAdmin people search.** It sends `GET /people?q=…`.
  `RecordsRequestHandler::handleQueryRequest` builds the query from
  `Person::$searchConditions`. Add an `Email` condition with qualifiers
  `any` and `email`, through a `getEmailConditions` callback (as
  `getRelatedToConditions` does) so that it can check the session and
  qualify `ID` with the table alias, since other conditions join tables
  that also have an `ID`.
- **Site search.** `SearchRequestHandler` does not use search conditions.
  It searches the fields listed for each class in `$searchClasses`, and the
  framework's `SearchRequestHandler.config.d/people.php` registers `User`
  with name and username fields for signed-in users. Add
  `SearchRequestHandler.config.d/user-email.php`, which appends an `sql`
  field for email when the session is staff. Config files load in sorted
  filename order, so its name must sort after `people.php`; it also does
  nothing if `User` is not registered.
- **One row per person.** Both match with
  `ID IN (SELECT PersonID FROM contact_points WHERE Class = <Email> AND Data LIKE "%term%")`,
  so several email points cannot duplicate a person. The term is escaped
  with `DB::escape`, as the neighbouring conditions do.
- **Staff only.** Both check `$GLOBALS['Session']->hasAccountLevel('Staff')`,
  the check the site's config files already use. The condition returns
  `FALSE` below staff, so a bare term falls back to the other fields and an
  `email:` term matches nobody. It must be a truthy string: the framework
  drops a condition that is `'0'`, and an `email:` term with no condition
  fails with "Query was empty".
- **Substring match.** Names and usernames match by `LIKE "%term%"`, so
  email does too. Exact matching (`Email::getByString`) is for looking up
  and de-duplicating an address, not for search.

## Validation

- [ ] As staff, `/people?q=<part of an address>` and
      `/people?q=email:<part of an address>` return the person, once
- [ ] As staff, `/search?q=<part of an address, without @>` lists the
      person among the people results
- [ ] As a student, neither search returns a person by email, including the
      student's own address; a name search still works
- [ ] `cypress/integration/people-search-email.js` passes, and fails
      against `develop`'s `Person.php`
- [ ] `php -l`, Rector, PHPStan, Psalm and PHP-CS-Fixer pass as
      `quality.yml` runs them
- [ ] `quality` and `test-e2e` checks green on the PR

## Risks / unknowns

- **Load order.** The site search field depends on `user-email.php` loading
  after the framework's `people.php`. A rename on either side could
  silently drop email from the site search.
- **Unindexed match.** `Data` is a text column, so the subquery scans the
  email points. That is the same kind of scan as the name `LIKE` matches.
- **`@` in the site search.** The framework's `SearchRequestHandler` passes
  the raw term to `MATCH ... AGAINST (... IN BOOLEAN MODE)` for its other
  classes, and MySQL 8 rejects `@` there with a syntax error. Any site
  search containing `@` fails before people are searched, for every user.
  This is older than this plan and is not fixed here.
- **Site search has no e2e coverage.** The e2e fixture tables lack the
  FULLTEXT indexes the site search queries, so `/search` fails for every
  term in that stack. The site search was checked by hand against the e2e
  image with the indexes added.

## Follow-ups

- Framework: have `SearchRequestHandler` quote or strip boolean-mode
  operators in the term (a quoted phrase, `"jdoe@example.org"`, parses), so
  a full email address can be typed into the site search.
- Fixtures: add the FULLTEXT indexes the site search queries, so it can be
  covered by e2e tests.
