# Third-party notices

Camera RAW Previews itself is licensed under the GNU Affero General Public
License, version 3 or later. See `COPYING`.

The prebuilt `bin/rs-fallback-linux-*` binaries that ship with the app bundle
third-party code. That code stays under its own licence; the AGPL does not
replace or override it. This file records the components, the licences this
project relies on, and where to get the corresponding source.

## LibRaw — LGPL-2.1 (statically linked)

The `rs-fallback` binary statically links LibRaw.

- Copyright (C) 2008-2025 LibRaw LLC and contributors.
- LibRaw is dual-licensed under LGPL-2.1 and CDDL-1.0. **This project uses the
  LGPL-2.1 option**, not the CDDL option. The full licence text is in
  `LICENSES/LGPL-2.1.txt`.
- The LibRaw version is pinned in `rs-fallback/build.rs`; release binaries
  currently use **0.22.3**. The corresponding upstream source is built from
  the official tarball:
  https://www.libraw.org/data/LibRaw-0.22.3.tar.gz
  SHA-256: `789f3c33466210a1a0907f747a97c715d21bbf4af712f257fcbbd90111b227e4`
- `rs-fallback/build.rs` also applies the upstream fix for CVE-2026-135167
  (commit d270dbf557ff1f68757e1b93a84b91c3c1a13ce7, "Sony YCC decoder: mask
  hufftable index") to `internal/losslessjpeg.h` and
  `src/decompressors/losslessjpeg.cpp`.
- LibRaw is statically linked, so LGPL-2.1 section 6 applies. The complete
  source for the app and the build scripts (`rs-fallback/build.rs`,
  `rs-fallback/build.sh` and `rs-fallback/Dockerfile.build`) are published at
  https://github.com/ariselseng/camerarawpreviews, so you can modify LibRaw
  and relink the binary.

**Written offer.** For at least three years from the date you received this
release, the maintainers of Camera RAW Previews will give you the complete
machine-readable source code for LibRaw 0.22.3 and the object code and/or
source and build scripts needed to relink a modified LibRaw into the
`rs-fallback` binary, for no more than the cost of performing the
distribution. Contact the project at
https://github.com/ariselseng/camerarawpreviews/issues.

Older releases may pin another LibRaw version; substitute that version in the
URL above. `rs-fallback/build.rs` in the corresponding commit is the
authoritative record of the version that was built.

## zlib — Zlib licence (statically linked)

- zlib 1.3 is built by `rs-fallback/build.rs` and statically linked into the
  `rs-fallback` binary.
- Source: https://github.com/madler/zlib/releases/download/v1.3/zlib-1.3.tar.gz
  SHA-256: `ff0ba4c292013dbc27530b3a81e1f9a813cd39de01ca5e0f8bf355702efa593e`
- Licence text: `LICENSES/Zlib.txt`.

## libjpeg-turbo — IJG, BSD-3-Clause and Zlib (statically linked)

- libjpeg-turbo 3.2.2 is built by `rs-fallback/build.rs` with SIMD enabled
  (SSE/AVX on x86_64, NEON on aarch64) and statically linked for JPEG encoding
  in the LibRaw bridge.
- Copyright (C) 2009-2026 D. R. Commander and libjpeg-turbo contributors.
- Source: https://github.com/libjpeg-turbo/libjpeg-turbo/releases/download/3.2.2/libjpeg-turbo-3.2.2.tar.gz
  SHA-256: `6d47c2b56790451c118a7a5d6a905c7a0f0ca51ba7adeaf5321f576d95ed385a`
- Licence texts: `LICENSES/IJG.txt`, `LICENSES/libjpeg-turbo.txt`.
- This software is based in part on the work of the Independent JPEG Group.

## Rust crates

The Rust dependency graph is pinned in `rs-fallback/Cargo.lock`; each crate is
used under the licence declared in its own package metadata. Direct
dependencies:

| Crate | Version | Licence |
| --- | --- | --- |
| `jxl-oxide` | 0.12.6 | MIT |
| `jpeg-encoder` | 0.7.1 | MIT |
| `tempfile` | 3.27.0 | MIT OR Apache-2.0 |
| `libc` | 0.2.186 | MIT OR Apache-2.0 |
| `cc` (build) | 1.2.63 | MIT OR Apache-2.0 |

MIT and Apache-2.0 licence texts are in `LICENSES/MIT.txt` and
`LICENSES/Apache-2.0.txt`. Copyright notices for the individual crates remain
in their upstream source distributions.

## Reporting a licensing problem

If you think a component is missing from this file, or you need source for a
specific release, open an issue at
https://github.com/ariselseng/camerarawpreviews/issues.
