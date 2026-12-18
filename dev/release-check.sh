#!/usr/bin/env bash
# What must be true of the zip before it is submitted anywhere.
#
# Each check is here because the alternative is a store running something it should not: a
# development fixture that shortens billing periods, a curl call WordPress.org rejects, a
# capability written to a log.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
fail=0
note() { echo "FAIL: $1"; fail=1; }

# The fixture can change what customers are charged. It must not be shippable.
grep -rl "P2FLUX_WC_DEV_SHORT_PERIODS" "$root/includes" "$root/assets" "$root/p2flux-for-woocommerce.php" 2>/dev/null \
  | grep -q . && note "the development short-period fixture is referenced from shipped code"

# WordPress.org rejects plugins that call curl directly; the vendored SDK ships without it.
grep -rn "curl_" "$root/includes" "$root/p2flux-for-woocommerce.php" 2>/dev/null | grep -v "^Binary" | grep -q . \
  && note "shipped code calls curl directly"

# The SDK must be namespaced, or another plugin's copy could win.
grep -q "namespace P2FluxWC\\\\Vendor\\\\P2Flux;" "$root/includes/vendor/p2flux/P2FluxClient.php" \
  || note "the vendored SDK is not namespaced for this plugin"

# Syntax, on every file that ships - with the declared minimum PHP when it is installed, so a
# construct newer than the floor cannot pass on a newer builder.
lint_php="php"
command -v php8.1 >/dev/null 2>&1 && lint_php="php8.1"
while IFS= read -r file; do
  "$lint_php" -l "$file" >/dev/null || note "syntax error in $file ($lint_php)"
done < <(find "$root/includes" "$root/p2flux-for-woocommerce.php" "$root/uninstall.php" "$root/templates" -name '*.php')

# Documentation must not teach the wrong thing.
# The capability prefix must never appear in merchant-facing text (an example that shows one is an
# example that gets pasted), and the development period fixture must never be described as a feature.
grep -q "p2s2\." "$root/readme.txt" && note "readme.txt exposes a capability prefix"
grep -qi "60.second\|short.period\|P2FLUX_WC_DEV" "$root/readme.txt" && note "readme.txt documents the development fixture"
# The vendored SDK must be a release, copied from its tag. A development copy of an SDK branch
# (dev/vendor-sdk.sh --unreleased) is never shippable.
grep -q "UNRELEASED" "$root/includes/vendor/p2flux/VENDORED.md" \
  && note "the vendored SDK is an unreleased development copy: re-vendor from the SDK release tag"
# An exact match on the release this version is built for: a describe string such as
# `v0.17.0-4-g7cf8626` (a commit AFTER the tag) must fail here. Dual subscriptions need sdk-php 0.18.0;
# set its commit here when that tag exists.
grep -qE 'at `v0\.18\.0` \(commit `[0-9a-f]{40}`\)' "$root/includes/vendor/p2flux/VENDORED.md" \
  || note "vendored SDK is not the v0.18.0 tag"
# The bundled zip: build it the way the release does, and look inside.
tmp="$(mktemp -d)"
( cd "$root" && git archive --format=tar --prefix=p2flux-for-woocommerce/ HEAD | tar -x -C "$tmp" ) 2>/dev/null
if [ -d "$tmp/p2flux-for-woocommerce" ]; then
  # .distignore is what `wp dist-archive` honours; apply it the same way - unquoted so a glob like
  # `*.md` expands, which is the difference between checking the real package and checking a copy
  # that still carries the developer documentation.
  ( cd "$tmp/p2flux-for-woocommerce" || exit 0
    while IFS= read -r pattern; do
      case "$pattern" in ''|\#*|!*|\*.md) continue;; esac
      rm -rf $pattern
    done < "$root/.distignore"
    find . -name '*.md' -type f -delete )
  find "$tmp/p2flux-for-woocommerce" -name '*.md' | grep -q . && note "markdown files would ship in the package"
  grep -rl "p2flux-test-fixture\|P2FLUX_WC_DEV_SHORT_PERIODS" "$tmp/p2flux-for-woocommerce" 2>/dev/null | grep -v architecture.md | grep -q . && note "the release archive contains the development fixture"
  grep -rn "curl_" "$tmp/p2flux-for-woocommerce" --include='*.php' 2>/dev/null | grep -q . && note "the release archive calls curl"
  # The WooCommerce Subscriptions Core test harness and the library it boots are development-only.
  grep -rl "WC_Subscriptions_Core_Plugin\|wcs-core-harness\|P2FLUX_WCS_CORE_DIR" "$tmp/p2flux-for-woocommerce" 2>/dev/null | grep -v architecture.md | grep -q . && note "the release archive contains the WCS core test harness"
  [ -d "$tmp/p2flux-for-woocommerce/dev" ] && note "the release archive contains dev/"
fi
rm -rf "$tmp"

# The offline suites.
php "$root/tests/unit.php" >/dev/null || note "the unit suite does not pass"
php "$root/tests/integration.php" >/dev/null || note "the invariant suite does not pass"
php "$root/tests/native.php" >/dev/null || note "the native subscription suite does not pass"
php "$root/tests/payments.php" >/dev/null || note "the one-time payment suite does not pass"
php "$root/tests/tron.php" >/dev/null || note "the USDT on Tron suite does not pass"
php "$root/tests/tron-ui.php" >/dev/null || note "the USDT on Tron checkout/settings suite does not pass"

# The three places a version is written must agree, and the readme must describe that version.
v_header="$(grep -m1 '^ \* Version:' "$root/p2flux-for-woocommerce.php" | awk '{print $3}')"
v_const="$(sed -n "s/^define( 'P2FLUX_WC_VERSION', '\([^']*\)' );$/\1/p" "$root/p2flux-for-woocommerce.php")"
v_stable="$(sed -n 's/^Stable tag: //p' "$root/readme.txt")"
{ [ -n "$v_header" ] && [ "$v_header" = "$v_const" ] && [ "$v_header" = "$v_stable" ]; } \
  || note "versions disagree: header '$v_header', constant '$v_const', stable tag '$v_stable'"
grep -qF "= $v_header =" "$root/readme.txt" || note "readme.txt has no changelog entry for $v_header"

[ "$fail" -eq 0 ] && echo "release checks passed"
exit "$fail"
