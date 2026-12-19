# Release notes guidelines

Every weekly release ships notes people can actually read. A deterministic
pass groups the merged pull requests into the sections below. An optional
summarizer pass polishes the wording. Both follow this file. When the two
disagree, the rules here win.

## Audience

Self-hosters and operators pulling the Docker image. They care about what
changed, what broke, and what they need to do. They do not care about the
internal shape of a refactor unless it affects them.

## Sections

Use these sections, in this order. Emit a section only when it has entries.
Never invent an entry to fill a section.

1. **Breaking Changes.** Only for changes that force action: a removed config
   key, a changed API shape, a tag that moved, a migration step. Lead with the
   breaking change, then state the migration in one or two concrete sentences.
   If nothing is breaking, this section does not appear.
2. **Security.** Security fixes only. Describe the fix and the user impact, not
   the exploit. No CVE theatre and no dramatization. A CVE identifier is fine to
   include; a paragraph about how bad it would have been is not.
3. **Added.** New user-facing capability: a new endpoint, a new dashboard, a
   new config option that does something.
4. **Fixed.** Bugs that were wrong and now are not. State the symptom a user
   would have seen, briefly.
5. **Changed.** Everything else that is user-relevant: refactors, performance
   work, removals, and any pull request that does not clearly fit elsewhere.
   This is the catch-all. It must never be empty when there were merged changes,
   and it must never drop an entry.
6. **Internal.** Housekeeping with no user impact: docs, tests, CI, dependency
   bumps, build, lint, and chores.

## Special cases

- **Emergency and hotfix changes** get no special section. Describe them by
  user impact in whichever section fits. A hotfix that is a security fix goes
  under Security. A hotfix that fixes a bug goes under Fixed. The urgency
  belongs in the wording, not in a separate heading.
- **Unmatched titles** fold into Changed. Do not drop a pull request because its
  title does not match a pattern.

## Voice and formatting

Follow the repository CODE_STYLE rules for prose:

- No Unicode em dash. Use a single ASCII hyphen, a comma, or a period.
- Short, concrete sentences. Specifics and numbers over modifiers.
- No filler. No "we're excited to announce", no "this release is packed with",
  no "dive in".
- Plain language. A self-hoster should understand each line without opening the
  pull request.

## Format

Markdown only, no surrounding prose and no code fences. Section headings as
`## <name>`. One entry per merged pull request as a bullet: the title, then the
pull-request link, in the form `([#<number>](<url>))`. Match the deterministic
pass's structure so the two passes read as one document.

## Hard rules for the summarizer

- Preserve every pull-request link that appears in the deterministic input. The
  links are load-bearing: they are how a reader verifies a claim.
- Do not introduce any link that was not in the deterministic input.
- Do not add facts, version numbers, or claims that the input titles and links
  do not support.
- Keep the section order and the section headings above.
- If the input is empty, say so plainly rather than inventing content.