---
title: "Multi-radar result cache is keyed on the input shapes, accepting slower warm runs"
author: Diego
date: 2026-11-28
standing: true
id: l-8f0be992
scope: repo
status: active
src: init-sessions
touches:
  - inc.multiCalculos.php
---

## Decided
- Cache entries were keyed by name plus flight level. Per-level unions were just named "1", "2" and so on, so a different set of radars got another set's stale result. The fix makes cached entries correct but costs hashing time.
- In the code: In inc.multiCalculos.php, the cache_operation() key is the operation type, the FL and a hash of the serialized input polygons. Do not go back to sha1(name . FL). Measured with 9 radars at FL150: cold run 75 s → 61 s, warm run 1.0 s → 4.3 s. Old files in cache/polygons/ are orphaned.

_From past Claude sessions here, Nov 24._
