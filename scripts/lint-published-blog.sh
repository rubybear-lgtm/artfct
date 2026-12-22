#!/usr/bin/env bash
set -euo pipefail

# Render every published blog post via `php artisan blog:render` and validate
# it with `skills/artfct-content/scripts/lint-content.py`.
#
# Exits 1 if any published post produces one or more linter errors (warnings
# are printed for visibility and do not fail the run).

if ! command -v php >/dev/null 2>&1; then
    echo "error: php is required to render blog posts." >&2
    exit 1
fi

if ! command -v python3 >/dev/null 2>&1; then
    echo "error: python3 is required to run skills/artfct-content/scripts/lint-content.py." >&2
    exit 1
fi

tmp_dir="$(mktemp -d)"
trap 'rm -rf "$tmp_dir"' EXIT

slug_output="$(php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach (app(App\Services\Blog\BlogContent::class)->all() as $post) {
    echo $post->slug . PHP_EOL;
}
')"

slugs=()
while IFS= read -r slug; do
    if [ -n "$slug" ]; then
        slugs+=("$slug")
    fi
done <<< "$slug_output"

if [ "${#slugs[@]}" -eq 0 ]; then
    echo "error: BlogContent::all() returned 0 published posts." >&2
    exit 1
fi

failed=0

for slug in "${slugs[@]}"; do
    rendered="${tmp_dir}/${slug}.html"
    php artisan blog:render "$slug" --out="$rendered" --quiet

    if ! python3 skills/artfct-content/scripts/lint-content.py "$rendered"; then
        failed=$((failed + 1))
    fi
done

if [ "$failed" -gt 0 ]; then
    echo ""
    echo "Blog content lint failed: ${failed} of ${#slugs[@]} published post(s) have linter errors." >&2
    exit 1
fi

echo ""
echo "Blog content lint passed: ${#slugs[@]} published post(s) checked with 0 errors."
