# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## Unreleased

### Security

- A deletion request leaves a marker in place of the frozen answers, so the certificate prints none
  instead of reading the applications again, and deletes the stored PDF that printed them. The PDF goes
  first, and data that cannot be written back whole is still erased: a deletion never leaves the copy in place.
- The element's field refuses a short name outside the questions the author is offered (those of the
  courses in categories where they manage templates); the one already saved stays valid.
- A disabled element type no longer copies answers into new certificate issues.
- An answer with a byte that is not UTF-8 no longer empties the issue's data when it is frozen.

### Fixed

- A template keeps issuing after the paragraph element is uninstalled: its paragraphs no longer reach a class that
  is gone, and they print no answer.
- A manager of one category's certificate templates is offered the questions of the enrolment
  methods of its courses (subcategories included), under the element's field and as paragraph
  variables, and may write them in a paragraph; before, only shared questions.
- A paragraph's variable keeps printing after its question is deleted also when the saved text
  spells the group's name with a comment, a tag or a character reference inside it.

### Added

- The `{{enrolapply:<short name>}}` certificate variables, for the paragraph element of
  `tool_certificate` 2026121400. Each prints what the element prints for that short name; the
  answers a template's paragraphs write are stored with the certificate issue like those of its
  elements (version 2026100502).
- The "Enrolment application answer" certificate element: the learner's answer to one question of
  their approved `enrol_apply` application, named by the question's short name. The answers a
  template prints are stored with the certificate issue when it is created (version 2026100500).

### Changed

- Printing a certificate that has a paragraph no longer reads and cleans the paragraphs of every template of
  the site: the short names they write are kept in a shared cache until a paragraph changes
  (version 2026100503).
- A real privacy provider replaces the null provider (version 2026100501): a data request exports
  the copy of the answers stored with the certificate issue, and a deletion request removes it from
  the issue's data, leaving the rest of the data in place.
- The help of the "Question short name" field says the printed answer is read by everybody who can
  see the certificate or verify it with its code.
- Release zips and GitHub downloads now carry `lang/pt_br`, with every other language in the
  repository: many sites install straight from GitHub. The package for the Moodle plugins
  directory stays English-only and is built apart.
