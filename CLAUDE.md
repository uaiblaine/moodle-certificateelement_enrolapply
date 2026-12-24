# Claude instructions for `certificateelement_enrolapply`

This file is auto-loaded as context whenever Claude works in this plugin's
directory tree. **Fleet-wide standards live in `~/dev/CLAUDE.md`** (coding
style, CI gates, lang-string rules, the `mdl` environment, git rules) — do not
repeat them here. This file keeps only what is true for this plugin, as rules
with a one-line reason each; keep it under ~250 lines, because every session
and every subagent pays for it on every cache write. Measurements, incidents
and the long version of a gotcha go to `docs/` (export-ignored) with a pointer
from the rule.

Plugin context: a **certificateelement** subplugin of `tool_certificate` ("Enrolment application answer") that
prints what the learner answered to one question of their enrolment application (`enrol_apply`),
named by the question's short name. It owns no table: the answers a template asks for are frozen
into `tool_certificate_issues.data` when a certificate is issued. Supports Moodle **5.3 only**
(`$plugin->requires = 2026100501`, `$plugin->supported = [503, 503]`), because the certificate
fork is mounted on the 5.3 stacks only and `enrol_apply` is Moodle 5.3.1+. CI is `uaiblaine/moodle-workflows`, one job in
`.github/workflows/ci.yml` — **update it when `supported` changes**. The plugin installs at
`admin/tool/certificate/element/enrolapply`, inside the certificate tool's own tree.

## Agent orchestration budget (fleet rule, repeated here on purpose)

Section 6 of `~/dev/CLAUDE.md` (`moodle-dev/CLAUDE.fleet.md`) is the authority and says why.
This short copy reaches sessions that do not load that file: cloud sessions and checkouts
outside `~/dev`. Every subagent gets the model and effort of its role from its agent
definition, and none runs on the session model.

| Role | model | effort | agent |
|---|---|---|---|
| Mechanical sweeps, greps, renames, counts, log reading | `haiku` | `medium` | `fleet-sweeper` |
| Checklists against evidence (handoff counts, spec lines against a sweep log, lang lockstep) | `haiku` | `high` | `fleet-checker` |
| Readers, measurers, graders | `sonnet` | `medium` | `fleet-reader` |
| Refuters and verifiers of a blocking finding | `sonnet` | `high` | `fleet-verifier` |
| Well-scoped implementation (established cause, settled design, written recipe) | `sonnet` | `medium` | `fleet-fixer` |
| Non-trivial implementation (open design, several files, long tasks) | `opus` | `medium`, `high` for tier 3 | `fleet-implementer` |
| Consolidators, critics, estimators, ADR and documentation drafters | `opus` | `medium` | `fleet-synthesist` |

- Launch the `Agent` tool with `subagent_type: "fleet-*"`; the definition carries the role's
  model and effort (`mdl claude-setup` installs them). Where they are not installed, pass
  `model` and `effort`. Aliases only; never `fable`; raise an implementer to `high` for a tier-3
  change (SQL, upgrade steps, privacy, web services, authentication, capabilities, file serving),
  to `xhigh` only for a long-horizon task whose prompt says why; never `xhigh`/`max` on Sonnet or
  Haiku.
- No long command inside a subagent: `mdl ci --matrix`, `mdl mutate` and Behat run from the
  main session in a background Bash command; a subagent runs the fast gate its prompt names and
  reports the command with its counts.
- Workflows only on the user's opt-in, every `agent()` with `agentType: 'fleet-*'`, under 10
  agents. Advisor off by default.
- Check once, in proportion: the tests of what you changed once, the tier's gate once on the
  final head, no benchmark or re-run of a passing test unless asked. Checks a rule requires
  (refusal tests, mutation sweep) stay, and a tier-3 change or a bug that is hard to reproduce
  gets as much checking as it needs.
- Do what was asked; list other work worth doing at the end and leave it alone. The same defect
  at a sibling is part of the fix.
- Think independently: another agent's finding or objection is a claim to check against the
  source, not an order, and only the owner authorises a commit, a push or a merge.

## Commands

```sh
mdl ci moodle-certificateelement_enrolapply --branch MOODLE_503_STABLE --php 8.4            # one leg
mdl ci moodle-certificateelement_enrolapply --branch MOODLE_503_STABLE --php 8.4 --db mariadb
mdl phpunit m503 certificateelement_enrolapply    # once the plugin is mounted on the stack
```

## Code layout

```
classes/element.php        the element: its one field (the question's short name), the PDF and editor rendering
classes/local/answers.php  the answers of a learner's approved applications in a course, by short name
classes/local/snapshot.php the answers frozen into an issue: capture(), read(), answer_of()
classes/observer.php       certificate_issued -> snapshot::capture()
classes/hook_callbacks.php the {{enrolapply:<short name>}} variables
db/caches.php              the short names the site's paragraphs write (shared, checked against the rows)
db/events.php              the one observer
db/hooks.php               the one hook callback
```

## Versions

`$plugin->version` counts in the Moodle 5.3 namespace (`20261005XX`), as every branch-per-version
plugin of the fleet does (`~/dev/CLAUDE.md`, "XMLDB, upgrades, privacy, versioning").

## Architecture gotchas

- **A question is named by its short name, never by its id.** A template lives in the system or a
  category context and serves many courses; each enrolment method has its own questions, with ids
  of their own, and a shared question has one id site-wide. The short name is the only key a
  template can carry across courses. `enrol_apply` freezes answers under `a_<fieldid>`, so the id
  is translated to the short name the field has NOW: a question deleted since, or renamed, no
  longer answers to its old short name.
- **An answer counts only for a question of the record's own method, or of a shared category**
  (`answers::questions()`: the category's `itemid` is the record's `enrolid`). It is the rule
  `enrol_apply`'s restore keeps (an answer it cannot map stays only as a shared question's), so an
  archive cannot make an application answer to another method's short name. A shared category
  counts whether or not the method still has it switched on: the answer row is the record that the
  question was asked. What an archive CAN do is carry any text under the course's own questions:
  restoring with user data is the trust boundary, here as in `enrol_apply`.
- **The answers are read through `enrol_apply`'s own readers** (`submission::read_snapshots()`,
  `answers::is_answer()`); the one inlined query lists the learner's approved records of the course
  by `courseid`, `userid` and `status`, the record's natural key. Keep it that narrow: every other
  column of that table has a rule in `enrol_apply`'s `CLAUDE.md`.
- **Values are printed as `enrol_apply` froze them**, which is display text in the applicant's
  language: "Yes"/"No" for a checkbox, the option's label for a menu, a long date for a date. That
  is the automatic detection: there is nothing to configure per type, and nothing to reformat,
  because the raw value is not kept. A date format chooser needs `enrol_apply` to keep it.
- **They are PLAIN text and `render_content()` writes HTML**: every value goes through `s()`.
- **Only the short names the template asks for are frozen, each present even when empty.** Free
  text is personal data, so nothing the certificate does not print is copied. The template asks
  through this plugin's elements and through the `{{enrolapply:...}}` variables of its paragraph
  elements (`snapshot::template_shortnames()`); an element type that starts printing variables
  must be added there, or its certificates read the applications live.
- **A paragraph's variables are read from its cleaned text** (core's `format_text()` without
  filters, then `certificateelement_paragraph`'s sanitiser), the text the values are put into.
  Reading the stored text misses a variable written with character references and freezes one
  inside a comment. A change to the paragraph's cleaning pipeline is mirrored in
  `snapshot::shortnames_in_paragraph()`. A present key is
  final (empty means "no answer when issued"); an absent one (an older issue, an element added
  later) is read live from the applications, which the retention sweep of `enrol_apply` may have
  deleted by then.
- **The plugin's provider exports and removes the copy; two cleanups still do not reach it**
  (README, "Data stored"): `tool_certificate`'s provider exports custom fields, never `issues.data`,
  so this plugin's provider reads the issues that carry the key (a LIKE filter, then a JSON decode)
  and exports or replaces only that key, with `snapshot::ERASED_KEY` (read as "no answer", never
  live again), and deletes the stored PDF. `enrol_apply`'s retention and a user account deletion leave
  the issue with the copy. The finder is the LIKE alone, so it can name a user whose data only
  holds the plugin's name as a value: nothing is exported or rewritten for them. The strip is a
  read-modify-write like the capture: a regeneration in flight can write the key back, which a
  deletion request survives because `tool_certificate`'s provider deletes the whole issue.
- **The first PDF is not always built from the frozen copy.** `issue_certificate()` releases the
  issuer's lock before the event, so a concurrent view of the activity can build the file first,
  and an issuer may build the file before it triggers the event: `render()` then reads live,
  which is the same answer at that moment. A regeneration that loaded the row before the observer
  wrote and saves after it drops the key (`create_issue_file()` writes its in-memory `data` back).
- **With several approved applications in a course the newest one that answered wins**, per short
  name: two methods are two intakes with questions of their own.
- **The newest approved record is used whatever the enrolment it led to became.** Its
  `userenrolmentid` is a reference that dangles by design (a restore writes 0), so it cannot say
  which record is behind the enrolment in force.

## Variables

- **Every question's short name is declared, whoever is logged in**: a certificate is also
  generated by cron or by an administrator, and an undeclared key prints nothing. So are the short
  names a saved paragraph writes, or deleting a question would empty an issued certificate's text.
- **Those are cached under a stamp of the paragraph rows, never invalidated by an event**
  (`snapshot::named_in_paragraphs()`): `tool_certificate` tells nobody that an element was saved, and a
  missed name prints nothing. Within a minute of a save nothing is kept: `timemodified` has one-second
  resolution. A write that leaves `timemodified` alone must purge the caches, as an upgrade does.
- **The variables are collected for every printed paragraph**, whatever it writes, and the hook does not
  say which. What this callback does per call must not grow with the site's templates.
- **`listed` follows the element's hint** (`answers::known_shortnames()` with
  `answers::author_categories()`): a manager of one category's templates is offered, and may write,
  the questions of the methods of its courses (subcategories included), never those of another
  category's. The element's field takes the same list: a short name outside it is refused unless
  it is the one the element already stores (a question deleted since keeps printing).
- **The label is the short name**, never the question's wording: several methods can word one
  short name differently.

## Testing notes

- Applications are built with `enrol_apply`'s own writers (`submission::create()` is typed on a
  form object; the tests insert the record and call `submission::write_answers()`), and the
  questions with core's custom field generator on the `enrol_apply` / `application` area.
- Issue through the certificate tool's generator with a course id, after `redirectMessages()`.
- The PDF is asserted through a mock of `\pdf::writeHTMLCell()`, fifth argument.

## When in doubt

Follow the patterns in existing files. The codebase is internally
consistent — if a new file feels like it matches no existing shape,
re-examine the approach.
