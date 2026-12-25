# Camera RAW Previews
[![Github All Releases](https://img.shields.io/github/downloads/ariselseng/camerarawpreviews/total.svg)](https://github.com/ariselseng/camerarawpreviews/releases) [![paypal](https://img.shields.io/badge/Donate-PayPal-green.svg)](https://www.paypal.me/AriSelseng/2EUR)

A Nextcloud app that generates previews for camera **RAW** images like .CR2, .CR3, .CRW, .DNG, .MRW, .NEF, .NRW, .RW2, .SRW, .ARW, etc.

This app also gives you previews of Adobe **InDesign** files (.INDD).

## How it works

The app tries several strategies in order, stopping at the first that succeeds:

1. **Embedded JPEG** — most RAW files carry a full-resolution JPEG preview baked in by the camera. This is fast and lossless.
2. **Embedded JPEG XL** — some DNG/ProRAW files store a larger preview as JPEG XL. It is used only when it is larger than the best embedded JPEG, and is converted to JPEG with the bundled fallback binary.
3. **MRW** — Minolta RAW files get their own dedicated extractor.
4. **InDesign** — Adobe InDesign documents embed a page preview in XMP.
5. **TIFF render** — for TIFF-based files with no embedded JPEG (e.g. plain TIFFs, some DNGs), plain `.tif`/`.tiff` files are tried with `vipsthumbnail` (libvips) first when installed; otherwise ImageMagick (Imagick) is used if available. The vips render runs in a separate process, so a decoder crash cannot take down PHP-FPM.
6. **rs-fallback** — a bundled native binary (built with [libraw](https://www.libraw.org/)) develops the RAW data directly. This is the last resort for files that have no extractable preview.

## Requirements

- The **gd** PHP module (required by Nextcloud itself).
- The bundled **rs-fallback** binary must be present and executable for JPEG XL preview conversion. Without it, files that only have a larger JPEG XL preview fall back to their embedded JPEG.
- The **imagick** PHP module or libvips' **vipsthumbnail** command (e.g. the
  `libvips-tools` package on Debian/Ubuntu) is optional. It is only needed for
  TIFF-based files with no embedded JPEG preview. When both are available,
  `vipsthumbnail` is preferred for plain `.tif`/`.tiff` files because it runs
  out of process.
- A reasonably high **memory_limit** in PHP (e.g. 512M or more for large RAW files).

## Installation

Install from the Nextcloud App Store:
https://apps.nextcloud.com/apps/camerarawpreviews


## Building the bundled binary

`rs-fallback` is built inside a Debian bullseye container (for an old glibc)
and copied to `bin/`:

```shell
$ bash rs-fallback/build.sh x86_64
$ bash rs-fallback/build.sh aarch64
```

`make rs-fallback` builds both. On an x86_64 host the aarch64 build needs QEMU
binfmt (`qemu-user-static`) or an aarch64 host. `make appstore` ships every
`bin/rs-fallback-linux-*` that exists, or require both explicitly:

```shell
$ make appstore rs_fallback_archs="x86_64 aarch64"
```

`rs-fallback/build.rs` downloads and checksum-verifies the pinned LibRaw, zlib
and libjpeg-turbo tarballs before building them. The build tools needed inside
the build container (or on a host building directly) are `curl`, `tar`,
`sha256sum`, `sh`, `make`, `g++`, `pkg-config`, `cmake`, and `nasm` on x86_64.

## Releasing

Binaries are built on GitHub (`rs-fallback build`). To publish a release locally:

1. Bump `<version>` in `appinfo/info.xml`, commit and push to `master`.
2. Put the App Store token in `~/.nextcloud/certificates/appstore-token` (or
   export `APPSTORE_TOKEN`, which takes precedence), then run:

```shell
$ install -m 600 /dev/null ~/.nextcloud/certificates/appstore-token
$ echo 'YOUR_TOKEN' > ~/.nextcloud/certificates/appstore-token   # https://apps.nextcloud.com/account/token
$ scripts/publish-release.sh
```

Or let the script do steps 1–2 for you: `scripts/publish-release.sh --bump`
proposes the next patch version (`--bump minor` or `--bump major` for larger
bumps), asks for confirmation, bumps `appinfo/info.xml`, commits and pushes it,
waits for CI, and continues with the release.

The script checks that `master` is pushed and CI is green, builds both
architectures on GitHub Actions, downloads the binaries, runs the full test
suite (`make tests`), builds and signs the package locally with
`~/.nextcloud/certificates`, creates the `v<version>` tag and GitHub release
with the package and signature, and uploads the release to the Nextcloud App
Store. Use `--dry-run` to stop after tests, building and signing,
`--nightly` for pre-releases, and `--notes-file FILE` for release notes
(defaults to `build/release-notes-<version>.md` if it exists).

## Development

Dependency and release checks:

- `make audit` runs `cargo audit` and `composer audit`.
- `make verify-libraw` asserts that the built binaries contain the expected
  LibRaw and libjpeg-turbo releases; `make appstore` runs it before packaging.

The bundled binary also statically links LibRaw, zlib and libjpeg-turbo,
which are not listed in `Cargo.lock` or `composer.lock`. Package audits cannot
see them, so check their upstream releases before a release; versions,
checksums and licences are in `THIRD_PARTY_NOTICES.md`. `rs-fallback/build.rs`
downloads all three from pinned URLs and verifies their SHA-256 checksums
before building. libjpeg-turbo is built with SIMD enabled (SSE/AVX on x86_64,
NEON on aarch64).

## Troubleshooting

If you get no preview, the RAW file may have no extractable embedded preview and the rs-fallback binary may not support that format. You can diagnose this with the bundled debug tool, which runs the exact same extraction pipeline the preview provider uses:

```shell
$ bin/extract-preview rawfile.dng
```

On success it reports which extractor handled the file, the JPEG size and whether the result decodes, and writes the preview next to the input. On failure it reports that no preview could be extracted.

## Licensing

The app is licensed under the GNU Affero General Public License, version 3 or
later; see `COPYING`.

The bundled `rs-fallback` binary includes third-party components under their
own licences, including LibRaw (LGPL-2.1), zlib and libjpeg-turbo. See
`THIRD_PARTY_NOTICES.md` and `LICENSES/` for details, source links and the
written offer for the LibRaw source.
