# Behavior: listings on the public pages stay bounded

## Rule

A public page that lists records shows a bounded page of them, so its cost
does not grow with the size of the school. The course sections directory
shows one term at a time, a page at a time; a person's profile shows their
most recent posts and links to the rest. Anything the page shows per listed
record is loaded for the whole page at once, and every record still passes
the same read checks it would if loaded on its own.

## Applies To

- The course sections directory, `GET /sections` in HTML
  (`Slate\Courses\SectionsRequestHandler`, template
  `sections/courseSections.tpl`).
- A person's profile page, `GET /people/<username>` in HTML (template
  `people/person.tpl`).
- The post lists on a course section's page, `GET /sections/<code>`.

The JSON, CSV and other API responses of these endpoints are not changed:
`GET /sections?format=json` still lists every section of every term unless
the request filters or limits it.

## Details

### Course sections directory

- **Current term by default.** With no `term` parameter at all, the
  directory shows the current term (the closest term: current, else next,
  else previous), as `?term=*current` does. The filter form shows that term
  selected. When the site has no terms, it shows all sections. A search
  (`?q=`) still looks across every term unless a term is given.
- **Other terms on request.** `?term=<handle>` shows that term (and its
  related terms, as before). `?term=` with an empty value (the form's
  "Any" option) shows every term.
- **Pages of 100.** The directory shows 100 sections per page with paging
  links below the table. `?limit=` and `?offset=` choose the page;
  `?limit=0` ("Show All") shows every matching section on one page.
- **Grouped order.** Sections are ordered by department title, then course
  title, then section code, which is the order the table groups them in, so
  a course's sections are not scattered across pages. An explicit `?sort=`
  still applies.
- **Same rows and counts.** For a given term the table lists the same
  sections with the same teachers, student counts, locations, schedules and
  terms as before. The student count counts current student enrollments
  whose person exists, exactly what the section's `ActiveStudents` lists,
  but without loading the people.

### Profile page

- **Ten most recent posts.** The profile lists the person's ten most
  recently published posts (same filters as before: published, not
  future-dated, public only for visitors who are not signed in).
- **Link to the rest.** When there are more, an "All posts by …" link leads
  to the blog index filtered to the author (`/blog?AuthorID=<id>`).

### Lists of posts

- On the profile page and a section page, the author, context, body, tags
  and comment count of every listed post are loaded for the whole list in a
  handful of `IN (…)` queries. The rendered posts are unchanged.
- A course section's computed title (course, teachers, schedule) is
  computed once per section per request, however many posts or rows show
  it.

### Cached records

- Sections, courses, terms, locations, schedules, departments and people
  (every user and student) are read
  through the framework's shared record cache (`$useCache`). A write to one
  of their tables through the same instance is seen by the next read; a
  write from anywhere else (another instance, a console command, direct
  SQL) within the cache lifetime (300 seconds).
- A change to a person's account level or status made through the site
  applies on that person's next request, including in a session that is
  already signed in. Made elsewhere, it applies to an existing session
  within the cache lifetime.
- Signing in and checking a password never use a cached copy: they read
  the account and its password as stored now, so a password or account
  change made anywhere applies to the next sign-in at once.
- The "closest term" ID lists (`Term::getClosestConcurrentTermIDs()`,
  `Term::getClosestMasterContainedTermIDs()`) are cached per day and for at
  most an hour, since which term is closest moves with the calendar.
