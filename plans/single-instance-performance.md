---
status: done
depends: []
specs:
  - specs/behaviors/public-page-listings.md
pr: 417
---

# Plan: Bounded public listings and cached lookups for one small instance

## Scope

A site should run on one small instance, with a typical page needing one or
two live SQL queries. Profiling a local container with made-up data found
the person page at 836 queries (it rendered every post by the author), the
section page at 126, the blog index at 163, and the sections directory at
1,524 queries for 207 sections; at about 3,500 sections the directory ran
out of its 256 MB memory, because it loaded every enrolled student's record
to count them.

In:

- the sections directory: current term by default, pages of 100, grouped
  order, one grouped query for student counts, teachers and the other
  per-row records loaded for the whole page;
- the profile page: the ten most recent posts and a link to the rest;
- the post lists on profile and section pages: what each post renders
  loaded for the whole list;
- `Section::getTitle()` computed once per section per request, and the
  advisee counts it orders teachers by cached;
- the shared record cache switched on for `Section`, `Course`, `Term`,
  `Location`, `Schedule`, `Department` and `Person` (people were first
  left out; the owner chose to cache them after review, see Notes), with
  `User::getByLogin()` and `verifyPassword()` reading fresh;
- the "closest term" ID caches scoped to the day, with a TTL.

Out: the framework pieces (write generations in `emergence/php-core`; the
per-request row cache, `prefetchRelated()`, content and tag caching, the
navigation's tag items and the APCu runtime in skeleton-v3) ship in their
own repositories. This plan only calls them where they exist
(`method_exists`), so it is safe to merge first.

## Implements

- `specs/behaviors/public-page-listings.md`: all of it.

## Approach

- `SectionsRequestHandler::handleBrowseRequest()` applies the directory
  defaults only when the response mode is HTML: `term` set to the closest
  term's handle when the request has no `term` key at all, `limit` 100 when
  the request has none, and an order by department title, course title and
  code when it gives no `sort`. `respond()` then calls
  `Section::prefetchForListing()` and `Section::primeActiveStudentsCounts()`
  for the listed sections (HTML, print and PDF). The template reads
  `$Section->getActiveStudentsCount()` and shows `pagingLinks` with "Show
  All".
- `Section::primeActiveStudentsCounts()` runs one `GROUP BY` over
  participants joined to people with the `ActiveStudents` conditions;
  `getActiveStudentsCount()` falls back to one `COUNT` for a section that
  was not primed.
- `Section::getTitle()` keeps computed titles in a per-request map by
  section ID, keyed on course, schedule and the write generation of the
  tables the title reads. `getAdviseeCounts()` keeps the advisee counts for
  the request and, keyed on the people table's write generation, in the
  shared cache for five minutes.
- `PeopleRequestHandler::getProfileBlogPosts()` fetches eleven posts to
  know whether there are more, keeps ten, and prefetches what they render.
- Each opted-in model declares its own `public static $useCache = true;`.
  The framework keys cached rows by the table's write generation, so saves,
  deletes and raw SQL through the instance (including `NestingBehavior`'s
  `Left`/`Right` rewrites on terms and locations) retire them at once.
  `User::getByLogin()` runs in `ActiveRecord::withoutCache()` (where the
  framework has it) and `verifyPassword()` checks the stored hash read
  from the database.

## Validation

- [x] PHP syntax check, Rector, PHPStan, Psalm and PHP-CS-Fixer pass the
      way CI runs them
- [x] In a local container with made-up data, signed in as a staff user, a
      student, and signed out: the home, blog, blog post, section, page,
      tag and own-profile pages render the same content as before; the
      directory for the current term and for all terms (`?term=&limit=0`)
      lists the same rows with the same teachers and student counts; the
      profile shows the same ten newest posts as before, then the link
- [x] Private and draft content stays hidden from those who could not see
      it before, with caches warmed by a staff user first
- [x] A signed-in user demoted and then disabled through the site from
      another session loses staff access, then all access, on their next
      request; a password changed outside the site applies to the next
      sign-in at once
- [x] A section renamed, a page retitled, deleted, tagged and untagged
      through the site shows on the next request
- [x] `GET /sections?format=json` still returns every section
- [x] Queries, SQL time and peak memory measured before and after; the
      directory stays flat in memory from 207 to about 3,500 sections

## Risks / unknowns

- **Writes from outside the instance** (a second instance, console
  commands, direct SQL) are seen only after the cache lifetime.
- **Paging the directory** changes what a bookmarked `/sections` shows:
  the current term, 100 at a time.

## Notes

- Measured in a local container with made-up data (see PR #417 for the
  table): the profile page went from 836 queries to 8 warm, the sections
  directory from 1,524 at 207 sections (and out of memory at about
  3,500) to 12 at either size, at 4.5 MB.
- The directory's default resolves to `?term=*current`, not the term's
  handle, so the filter form keeps "Current" selected; `Term::getClosest()`
  remembers its answer for the request so the default costs no extra
  lookup.
- Writes made outside the PHP process (direct SQL while seeding) were not
  seen until php-fpm reloaded: expected, and bounded in production by the
  300 s TTL.

- After review the owner decided people are cached like the other models:
  changes through the UI or API invalidate at once, a disabled account
  working for a few minutes after a change made elsewhere is acceptable,
  and person lookups for attribution are a large share of each page.
  Credential checks are the exception and always read the database.

## Follow-ups

- The form fields above the directory (`termField`, `courseField`,
  `locationField`, `scheduleField`) still load every term, course,
  location and schedule on each request; they could share a cached list.
