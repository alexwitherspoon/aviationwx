#!/usr/bin/env bash
# collect-release-notes.sh: deterministic release-notes collector.
#
# Reads a raw GitHub generate-notes body on stdin and writes grouped,
# deduplicated, attribution-stripped release notes on stdout. This is the
# deterministic floor of the release-notes pipeline: it always runs first and
# produces shippable markdown, so a release never ships placeholder notes
# just because a summarizer was unavailable.
#
# Contract (asserted by tests/Unit/ReleaseNotesCollectorTest.php):
#   - Every pull-request line in the input appears in the output exactly once.
#     Unmatched titles fold into Changed; no line is ever dropped.
#   - "by @author" attribution is stripped.
#   - Duplicate pull-request URLs collapse to a single entry.
#   - Empty or unparseable input produces empty output (zero bytes) so the
#     workflow can fall through to the template. The workflow gates on content,
#     not exit code, so a quiet week is a clean zero-byte result, not an error.
#   - If input still referenced pull requests but fewer lines parsed than
#     referenced, the difference is warned on stderr, so a drifted
#     generate-notes shape is visible instead of silent.
#
# Section order is fixed by .github/release-notes-guidelines.md:
#   Breaking Changes, Security, Added, Fixed, Changed, Internal.
# Only sections that have entries are emitted.

set -euo pipefail

# The six sections in canonical order.
SECTIONS=(
  "Breaking Changes"
  "Security"
  "Added"
  "Fixed"
  "Changed"
  "Internal"
)

# Unit separator for the internal record buffer. PR titles and URLs never
# contain it, so splitting a record back apart is unambiguous.
US=$'\x1f'

# One record per unique pull request: "section<US>title<US>url", kept in input
# order so each section lists its entries in the order they were merged.
RECORDS=()
# Dedupe on the pull-request URL, not the title: the same PR can appear more
# than once across a long history, and the title can repeat across PRs.
declare -A SEEN=()

# Classify a PR title into one of the six sections.
#
# Order of checks matters. Breaking and Security are checked first because they
# outrank the conventional-commit type: a "feat!:" is a breaking change, and a
# "fix: CVE-..." is a security fix. Everything unmatched lands in Changed, which
# is the catch-all that keeps the "drop nothing" guarantee true.
classify_title() {
  local title="$1"
  local lower="${title,,}"

  # Breaking: an explicit BREAKING prefix, the phrase "breaking change", or the
  # conventional "!" marker (feat!:, fix(scope)!:) directly before the colon.
  # The type token may carry digits, hyphens, or underscores (feat2!:) and a
  # scope may sit after a space (feat (api)!:); both are real titles, and
  # both are breaking. Negated forms ("non-breaking", "no breaking change")
  # describe changes that are not breaking, so they are stripped before the
  # phrase match; a real "feat!:" still breaks via the marker check.
  local neg="${lower//non-breaking/}"
  neg="${neg//no breaking/}"
  if [[ "$neg" == breaking* || "$neg" == *"breaking change"* ]]; then
    printf 'Breaking Changes'
    return
  fi
  if [[ "$title" =~ ^[A-Za-z0-9_-]+[[:space:]]*(\([^\)]*\))?!: ]]; then
    printf 'Breaking Changes'
    return
  fi

  # Security: a security:/sec: prefix, or an explicit vulnerability marker.
  # Kept tight on purpose. A title that only mentions "security" as a feature
  # (security headers, security review) is a feature, not a security fix, and
  # belongs in its type bucket instead. Same for injection: the bare word
  # picks up everyday engineering titles ("dependency injection"), so only
  # known injection vectors count.
  if [[ "$lower" =~ ^(security|sec)(\([^\)]*\))?!?: ]] \
    || [[ "$lower" == *"cve-"* || "$lower" == *"vulnerab"* \
        || "$lower" == *"xss"* || "$lower" == *"csrf"* \
        || "$lower" == *"smuggling"* ]] \
    || [[ "$lower" =~ (sql|command|shell|ldap|xxe)[[:space:]_-]*injection ]]; then
    printf 'Security'
    return
  fi

  # Conventional type token, with or without a scope: "feat", "fix(api)".
  # Same widening as the breaking check: digits, hyphens, underscores, and an
  # optional space before the scope all stay part of the token.
  local type
  if [[ "$title" =~ ^([A-Za-z0-9_-]+)[[:space:]]*(\([^\)]*\))?!?: ]]; then
    type="${BASH_REMATCH[1],,}"
  else
    # No conventional prefix. Fall back to the leading word so "Add ..." and
    # "Fix ..." still land in the right bucket. Anything else falls through to
    # Changed below.
    type="$(printf '%s' "${title%% *}" | tr '[:upper:]' '[:lower:]' | tr -cd '[:alnum:]')"
  fi

  case "$type" in
    feat|feature|add|new)
      printf 'Added'
      ;;
    fix|bugfix|hotfix|patch)
      printf 'Fixed'
      ;;
    docs|doc|document|documentation|test|tests|ci|build|chore|style|deps|lint)
      printf 'Internal'
      ;;
    *)
      # Changed is the catch-all: refactor, perf, removals, domain nouns, and
      # everything unmatched. It must never be empty when input had PR lines.
      printf 'Changed'
      ;;
  esac
}

# Render one collected pull request as a markdown bullet. The PR number is a
# link so the body stays scannable; the full URL is kept because the workflow's
# integrity check verifies every pass-1 URL survives into the final body.
render_bullet() {
  local title="$1" url="$2"
  # Markdown metacharacters in a PR title must render as literal text, not as
  # markup: [ and ] can forge a link, < and > can open an HTML tag. Escape
  # backslashes first so the escapes added here are not re-escaped. URLs come
  # from the anchored PR_RE pattern and cannot carry these characters.
  title="${title//\\/\\\\}"
  title="${title//\[/\\[}"
  title="${title//\]/\\]}"
  title="${title//</\\<}"
  title="${title//>/\\>}"
  local prnum="${url##*/}"
  if [[ "$prnum" =~ ^[0-9]+$ ]]; then
    printf -- '- %s ([#%s](%s))\n' "$title" "$prnum" "$url"
  else
    printf -- '- %s (%s)\n' "$title" "$url"
  fi
}

# generate-notes wraps every pull request in "* <title> by @<author> in <url>".
# The URL anchors the end of the line, so a greedy title match still lands on
# the trailing attribution rather than an "@"/"in" that happens to be in a
# title. The author class admits the "[bot]" suffix GitHub renders into bot
# attribution (@dependabot[bot]), and the title group admits an empty title:
# both are real merged pull requests, and the contract is that no line is
# ever dropped.
PR_RE='^[[:space:]]*\*[[:space:]]+(.*) by @([^[:space:]]+) in (https://github\.com/[^/]+/[^/]+/pull/[0-9]+)[[:space:]]*$'

# Two counters for the drift warning below: pr_refs counts input lines that
# reference a pull request, matched counts the lines that parsed. Dedupe
# collapses duplicates, so the comparison is parsed-vs-referenced, never
# records-vs-referenced: a duplicate still parses, a drifted line does not.
pr_refs=0
matched=0
while IFS= read -r line || [[ -n "$line" ]]; do
  # Normalize CRLF so a stray \r never leaks into a title or URL.
  line="${line%$'\r'}"
  if [[ "$line" == *"/pull/"* ]]; then
    pr_refs=$((pr_refs + 1))
  fi
  if [[ "$line" =~ $PR_RE ]]; then
    matched=$((matched + 1))
    title="${BASH_REMATCH[1]}"
    url="${BASH_REMATCH[3]}"
    if [[ -n "${SEEN[$url]:-}" ]]; then
      continue
    fi
    SEEN["$url"]=1
    section="$(classify_title "$title")"
    RECORDS+=("${section}${US}${title}${US}${url}")
  fi
done

# Lines that referenced a pull request but failed to parse mean the
# generate-notes line shape drifted. Warn loudly so the loss is visible
# in the step log. Whatever survives still ships; a fully drifted week
# falls through to the template. A release never dies over notes.
if [ "$pr_refs" -gt "$matched" ]; then
  echo "warning: $((pr_refs - matched)) of $pr_refs pull-request lines did not parse; the generate-notes line shape may have drifted" >&2
fi

# Nothing parsed (quiet week, malformed body, or empty input): emit zero bytes
# and let the workflow fall through to the template.
if [[ ${#RECORDS[@]} -eq 0 ]]; then
  exit 0
fi

# Emit sections in canonical order, skipping any with no entries. A blank line
# separates sections so the footer the workflow appends stays visually distinct.
first=1
for section in "${SECTIONS[@]}"; do
  emitted=0
  for rec in "${RECORDS[@]}"; do
    IFS="$US" read -r rec_section rec_title rec_url <<< "$rec"
    if [[ "$rec_section" != "$section" ]]; then
      continue
    fi
    if [[ $emitted -eq 0 ]]; then
      if [[ $first -eq 0 ]]; then
        printf '\n'
      fi
      printf '## %s\n' "$section"
      first=0
      emitted=1
    fi
    render_bullet "$rec_title" "$rec_url"
  done
done