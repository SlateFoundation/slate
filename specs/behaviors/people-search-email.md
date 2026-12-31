# Behavior: finding people by email address

## Rule

Staff can find a person by typing part of one of their email addresses into
a people search. Nobody below staff can: for them an email never makes a
person match, because email addresses are only shown to staff.

## Applies To

- The people search in SlateAdmin ("Search all people…" in the People
  section), which sends its query to `GET /people?q=…` and is answered by
  `Slate\People\PeopleRequestHandler` through the search conditions of
  `Emergence\People\Person`. Any other caller of `/people?q=` gets the same
  behavior.
- The site search box at the top of every page, `GET /search?q=…`
  (`SearchRequestHandler`), in its people results.

## Details

### What matches

- **Every email point.** A person matches when any of their email contact
  points (`Emergence\People\ContactPoint\Email`) contains the typed text, not
  only their primary email.
- **Part of an address.** The match is a substring match, like the name and
  username matches beside it: `jdoe@`, `@example.org` and the full address
  all find the person. Case follows the database collation, as for names.
- **One row per person.** A person with several matching email points is
  listed once.

### In the SlateAdmin people search

- A bare term is matched against email along with first name, last name and
  the other `any` conditions, so the person matches if any of them does.
- The `email:` qualifier matches against email only, e.g.
  `email:@example.org`.

### In the site search

- The typed text is matched against email along with first name, last name,
  username and full name, and a person matching any of them is listed among
  the people results.
- **Known gap: `@`.** The site search also runs a boolean-mode full-text
  match for pages, posts, tags, courses and sections, and MySQL rejects an
  `@` in that mode. So the site search currently fails on any term with an
  `@`, a full address included, before it reaches people. Part of an address
  without the `@` (`jdoe`, `example.org`) matches. Fixing this belongs to the
  framework's `SearchRequestHandler`; see the plan's follow-ups.

### Who can search by email

- **Staff and above only.** Email matching applies only when the signed-in
  user's account level is `Staff` or higher, the same level at which
  `PrimaryEmail` is enumerable.
- **Below staff, no match by email.** For a student, a guardian or any other
  user below staff, and for a visitor who is not signed in, an email never
  makes a person match: a bare term matches on the other fields only, and an
  `email:` term matches nobody. This holds even for the user's own record,
  so a search result never confirms an address.
