# Vendored: p2flux/sdk-php

Source: https://github.com/P2Flux/sdk-php UNRELEASED `feat/tron` (commit `dd6eacdc04911588762f03e0296ce05eb1faeab6`), copied by
`dev/vendor-sdk.sh --unreleased` from the commit itself, not from a working tree. NOT A RELEASE: re-vendor
from the SDK release tag before building a release (dev/release-check.sh refuses this copy).

Two edits, both mechanical:

- `namespace P2Flux` becomes `namespace P2FluxWC\Vendor\P2Flux`, so this copy cannot collide with
  another plugin's copy of the same SDK.
- `CurlTransport.php` is not copied. This plugin always supplies its own `wp_remote_request` transport, and
  WordPress.org rejects plugins that call curl directly.

Do not edit these files. Fix the SDK upstream, tag it, and re-run the script.
