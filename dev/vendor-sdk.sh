#!/usr/bin/env bash
# Vendor the P2Flux PHP SDK into this plugin.
#
# Two things this does that a plain copy does not:
#
#   The namespace is rewritten to P2FluxWC\Vendor\P2Flux. Another plugin on the same site may bundle
#   its own copy of this SDK, and whichever loaded first would otherwise win silently - a version
#   skew nobody can see, in the code that moves money. class_exists() guards do not solve that; they
#   ARE that.
#
#   CurlTransport is deliberately not copied. WordPress.org rejects plugins that call curl directly,
#   and this plugin always passes wp_remote_post, so the file would be dead weight that fails review.
#
# Usage: dev/vendor-sdk.sh ../p2flux_sdk_php v0.7.3
#        dev/vendor-sdk.sh ../p2flux_sdk_php --unreleased feat/tron   (development only)
#
# --unreleased copies an exact COMMIT that has no release tag yet, so a branch can be tested against an
# SDK branch. VENDORED.md then says UNRELEASED, and dev/release-check.sh refuses to build a release from
# it: re-vendor from the release tag before shipping.
#
# The files are read from the TAG itself (git show <tag>:src/...), never from the SDK working tree,
# so a dirty checkout or a commit ahead of the tag cannot be vendored under the tag's name - and the
# SDK repository is left exactly as it was. A tag is required and must be an exact vX.Y.Z tag.
set -euo pipefail

src="${1:-../p2flux_sdk_php}"
tag="${2:-}"
dest="$(cd "$(dirname "$0")/.." && pwd)/includes/vendor/p2flux"
unreleased=""

[ -d "$src/src" ] || { echo "not an SDK checkout: $src" >&2; exit 1; }
if [ "$tag" = "--unreleased" ]; then
  ref="${3:-}"
  [ -n "$ref" ] || { echo "give the ref to vendor after --unreleased" >&2; exit 1; }
  commit="$(git -C "$src" rev-parse --verify -q "$ref^{commit}")" || { echo "no commit $ref in $src" >&2; exit 1; }
  # Read from the commit itself, like a tag: the working tree is never copied.
  tag="$commit"
  unreleased="$ref"
else
  [[ "$tag" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "give an exact release tag, e.g. v0.7.3 (got '$tag')" >&2; exit 1; }
  commit="$(git -C "$src" rev-parse --verify -q "refs/tags/$tag^{commit}")" || { echo "no tag $tag in $src" >&2; exit 1; }
fi

mkdir -p "$dest"
for file in P2FluxException.php ChargeResult.php P2FluxClient.php Keccak.php; do
  git -C "$src" show "$tag:src/$file" | sed 's/^namespace P2Flux;$/namespace P2FluxWC\\Vendor\\P2Flux;/' > "$dest/$file"
done
git -C "$src" show "$tag:LICENSE" > "$dest/LICENSE"

if grep -rn 'curl_' "$dest"/*.php; then
  echo "vendored SDK still calls curl - WordPress.org will reject this" >&2
  exit 1
fi

if [ -n "$unreleased" ]; then
  source_line="Source: https://github.com/P2Flux/sdk-php UNRELEASED \`$unreleased\` (commit \`$commit\`), copied by
\`dev/vendor-sdk.sh --unreleased\` from the commit itself, not from a working tree. NOT A RELEASE: re-vendor
from the SDK release tag before building a release (dev/release-check.sh refuses this copy)."
else
  source_line="Source: https://github.com/P2Flux/sdk-php at \`$tag\` (commit \`$commit\`), copied by \`dev/vendor-sdk.sh\`
from the tag itself, not from a working tree."
fi

cat > "$dest/VENDORED.md" <<NOTE
# Vendored: p2flux/sdk-php

$source_line

Two edits, both mechanical:

- \`namespace P2Flux\` becomes \`namespace P2FluxWC\Vendor\P2Flux\`, so this copy cannot collide with
  another plugin's copy of the same SDK.
- \`CurlTransport.php\` is not copied. This plugin always supplies its own \`wp_remote_request\` transport, and
  WordPress.org rejects plugins that call curl directly.

Do not edit these files. Fix the SDK upstream, tag it, and re-run the script.
NOTE

echo "vendored $tag ($commit) -> $dest"
