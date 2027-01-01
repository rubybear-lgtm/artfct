#!/usr/bin/env bash
set -euo pipefail

# The same decision gates hosted MCP, Octane isolation and the self-hosted
# matrix. Only known non-runtime paths may skip. Unexpected input runs all.
# Inputs are the GitHub event name and full PR base/head commit SHAs.

run_all() {
    echo "$1" >&2
    echo true
    exit 0
}

if [[ "$#" != 3 || "$1" != pull_request ]]; then
    run_all 'Running: not a pull request, or missing event inputs.'
fi

base="$2"
head="$3"
if [[ ! "$base" =~ ^[0-9a-f]{40}$ || ! "$head" =~ ^[0-9a-f]{40}$ ]]; then
    run_all 'Running: malformed PR base/head SHA.'
fi

# Do not parse quoted filenames or hide renamed/deleted runtime files. An
# unresolved merge base, failed diff or empty diff is not evidence to skip.
if ! changed="$(mktemp)"; then
    run_all 'Running: could not allocate diff file.'
fi
trap 'rm -f "$changed"' EXIT

if ! git diff --no-renames --name-only -z "$base...$head" -- > "$changed"; then
    run_all 'Running: could not determine changed files.'
fi

if [[ ! -s "$changed" ]]; then
    run_all 'Running: empty diff.'
fi

while IFS= read -r -d '' file; do
    if [[ -z "$file" || "$file" =~ [[:cntrl:]] ]]; then
        run_all 'Running: malformed changed filename.'
    fi

    case "$file" in
        # Guidance and template markdown is served by MCP; verification
        # checks the runbook, README and the linked design-system spec.
        resources/guidance/* | resources/templates/* | docs/mcp-runbook.md | docs/specs/36-design-system.md | docs/composio-toolkit.md | README.md)
            run_all "Running: MCP runtime or verification input: $file"
            ;;
        # Known documentation, independent CI workflows and release/staging
        # test fixtures. The application still gates their dedicated tests.
        CHANGELOG.md | AGENTS.md | CLAUDE.md | RELEASING.md | \
        docs/market-analysis.md | docs/prd.md | \
        docs/pr-evidence/rub-528/heard-about-upgrade-desktop.png | docs/pr-evidence/rub-528/heard-about-upgrade-other-desktop.png | \
        docs/pr-evidence/rub-528/privacy-after-desktop.png | docs/pr-evidence/rub-528/privacy-after-mobile.png | \
        docs/pr-evidence/rub-528/privacy-before-desktop.png | docs/pr-evidence/rub-528/privacy-before-mobile.png | \
        docs/pr-evidence/rub-530/docs-prompt-after-desktop.jpg | docs/pr-evidence/rub-530/docs-prompt-before-desktop.jpg | \
        docs/pr-evidence/rub-598/consent-after-desktop.png | docs/pr-evidence/rub-598/consent-before-desktop.png | \
        docs/screenshots/handoffs-desktop.png | docs/screenshots/handoffs-mobile.png | \
        .github/workflows/claude-code-review.yml | .github/workflows/claude.yml | .github/workflows/opencode-review.yml | \
        .github/workflows/index-watch.yml | .github/workflows/indexnow.yml | .github/workflows/mcp-live.yml | .github/workflows/polis-advisories.yml | \
        .github/workflows/pest-coverage.yml | .github/workflows/release-to-production.yml | .github/workflows/staging-acceptance.yml | \
        scripts/release/ci-checks.test.mjs | scripts/release/credential-check.test.mjs | scripts/release/expected-tools.test.mjs | \
        scripts/release/git-gates.test.mjs | scripts/release/github.test.mjs | scripts/release/railway-api.test.mjs | \
        scripts/release/railway-poller.test.mjs | scripts/release/release-notes.test.mjs | scripts/release/self-hosted-workflow.test.mjs | \
        scripts/release/smoke.test.mjs | scripts/release/workflow.test.mjs | scripts/release/mcp-e2e-scope.test.mjs | \
        scripts/staging/accept.test.mjs | scripts/staging/authorize.test.mjs | scripts/staging/policy.test.mjs | \
        scripts/staging/sha.test.mjs | scripts/staging/target.test.mjs | scripts/staging/workflow.test.mjs | \
        skills/artfct-init/scripts/test-init.mjs | \
        presentation.html | presentation-nontech.html | test.html | \
        public/images/landing/ask.jpg | public/images/landing/find.jpg | public/images/landing/share.jpg | public/images/landing/use.jpg | \
        public/images/landing/hero-burst.jpg | public/images/landing/hero-clay.jpg | public/images/landing/hero-ox.jpg | public/images/landing/hero-sage.jpg | \
        resources/js/pages/blog.tsx | resources/js/pages/blog-show.tsx | resources/js/pages/landing.tsx | \
        resources/js/components/launch-figures.tsx | resources/js/components/contradicting-figures.tsx | \
        resources/css/landing.css | resources/css/landing-campaign.css | resources/css/landing-showcase.css | resources/css/landing-story.css | \
        tests/Browser/BlogArticleBrowserTest.php | tests/Browser/BlogContentCtaBrowserTest.php | tests/Browser/PrivacyDisclosureTest.php)
            ;;
        *)
            run_all "Running: changed file not on non-runtime skip list: $file"
            ;;
    esac
done < "$changed"

# read returns false at EOF and leaves any unterminated record in file.
if [[ -n "$file" ]]; then
    run_all 'Running: incomplete diff record.'
fi

echo 'Skipping: every changed file is a known non-runtime path.' >&2
echo false
