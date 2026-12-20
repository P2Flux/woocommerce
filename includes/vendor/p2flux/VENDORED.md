# Vendored: p2flux/sdk-php

Source: https://github.com/P2Flux/sdk-php at `v0.18.0` (commit `535e9f6c89d5a9dcbe8135f6b1e726a55bf18141`), copied by `dev/vendor-sdk.sh`
from the tag itself, not from a working tree.

Two edits, both mechanical:

- `namespace P2Flux` becomes `namespace P2FluxWC\Vendor\P2Flux`, so this copy cannot collide with
  another plugin's copy of the same SDK.
- `CurlTransport.php` is not copied. This plugin always supplies its own `wp_remote_request` transport, and
  WordPress.org rejects plugins that call curl directly.

Do not edit these files. Fix the SDK upstream, tag it, and re-run the script.
