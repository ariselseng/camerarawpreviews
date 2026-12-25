use std::env;
use std::path::{Path, PathBuf};
use std::process::Command;

const LIBRAW_VERSION: &str = "0.22.3";
const LIBRAW_URL: &str = "https://www.libraw.org/data/LibRaw-0.22.3.tar.gz";
const LIBRAW_SHA256: &str = "789f3c33466210a1a0907f747a97c715d21bbf4af712f257fcbbd90111b227e4";

const ZLIB_VERSION: &str = "1.4";
const ZLIB_URL: &str = "https://github.com/madler/zlib/releases/download/v1.4/zlib-1.4.tar.gz";
const ZLIB_SHA256: &str = "02dd159783677a749c04adbdd02b55b8a2bcc7e054f51b76b549199a916ad584";

const LIBJPEG_VERSION: &str = "3.2.2";
const LIBJPEG_URL: &str = "https://github.com/libjpeg-turbo/libjpeg-turbo/releases/download/3.2.2/libjpeg-turbo-3.2.2.tar.gz";
const LIBJPEG_SHA256: &str = "6d47c2b56790451c118a7a5d6a905c7a0f0ca51ba7adeaf5321f576d95ed385a";

fn main() {
    println!("cargo:rerun-if-changed=build.rs");
    println!("cargo:rerun-if-changed=src/libraw_bridge.cpp");

    let out_dir = PathBuf::from(env::var("OUT_DIR").expect("OUT_DIR is not set"));
    let zlib_src = ensure_zlib(&out_dir);
    let libraw_src = ensure_libraw(&out_dir, &zlib_src);
    let libjpeg_src = ensure_libjpeg(&out_dir);
    let libjpeg_build = libjpeg_src.join("build");

    // Compile the bridge first so its archive appears before libraw on the
    // linker command line (static link order matters).
    cc::Build::new()
        .cpp(true)
        .file("src/libraw_bridge.cpp")
        .include(&libraw_src)
        .include(&zlib_src)
        .include(&libjpeg_src)
        .include(libjpeg_src.join("src"))
        .flag_if_supported("-w")
        .compile("crp_libraw_bridge");

    let libraw_lib_dir = libraw_src.join("lib");
    println!("cargo:rustc-link-search=native={}", libraw_lib_dir.display());
    println!("cargo:rustc-link-lib=static=raw");
    println!("cargo:rustc-link-search=native={}", zlib_src.display());
    println!("cargo:rustc-link-lib=static=z");
    println!("cargo:rustc-link-search=native={}", libjpeg_build.display());
    println!("cargo:rustc-link-lib=static=turbojpeg");
    println!("cargo:rustc-link-lib=m");
    println!("cargo:rustc-link-lib=dl");
}

fn ensure_zlib(out_dir: &Path) -> PathBuf {
    let src = out_dir.join(format!("zlib-{ZLIB_VERSION}"));
    let lib = src.join("libz.a");
    if lib.exists() {
        return src;
    }

    let archive = out_dir.join(format!("zlib-{ZLIB_VERSION}.tar.gz"));
    fetch_and_verify(ZLIB_URL, &archive, ZLIB_SHA256);
    if !src.exists() {
        extract(&archive, out_dir);
    }
    if !src.exists() {
        panic!("zlib archive did not extract to {}", src.display());
    }

    run(
        Command::new("sh").arg("configure").current_dir(&src),
        "configure zlib",
    );
    let mut make = Command::new("make");
    make.arg(format!("-j{}", jobs())).arg("libz.a").current_dir(&src);
    run(&mut make, "build zlib");
    if !lib.exists() {
        panic!("zlib build did not produce {}", lib.display());
    }
    src
}

fn ensure_libraw(out_dir: &Path, zlib_src: &Path) -> PathBuf {
    let src = out_dir.join(format!("LibRaw-{LIBRAW_VERSION}"));
    let lib = src.join("lib").join("libraw.a");
    let patch_marker = src.join(".crp-patched-cve-2026-135167");
    if lib.exists() && patch_marker.exists() {
        return src;
    }

    let archive = out_dir.join(format!("LibRaw-{LIBRAW_VERSION}.tar.gz"));
    fetch_and_verify(LIBRAW_URL, &archive, LIBRAW_SHA256);
    if !src.exists() {
        extract(&archive, out_dir);
    }
    if !src.exists() {
        panic!("LibRaw archive did not extract to {}", src.display());
    }
    if !src.join("configure").exists() {
        panic!("LibRaw source is missing configure script");
    }

    apply_libraw_patches(&src);

    let zlib_include = zlib_src.to_str().expect("non-UTF8 zlib path");
    let mut configure = Command::new("./configure");
    configure
        .arg("--disable-shared")
        .arg("--enable-static")
        .arg("--disable-examples")
        .arg("--disable-openmp")
        .arg("--disable-lcms")
        .arg("--disable-jasper")
        .arg("--disable-jpeg")
        .arg("--disable-rawspeed")
        .arg("--disable-demosaic-pack-GPL2")
        .arg("--disable-demosaic-pack-GPL3")
        .arg("--disable-demosaic-pack-LGPL")
        .env("CPPFLAGS", format!("-I{zlib_include}"))
        .env("LDFLAGS", format!("-L{zlib_include}"))
        .current_dir(&src);
    run(&mut configure, "configure LibRaw");

    let mut make = Command::new("make");
    make.arg(format!("-j{}", jobs()))
        .arg("lib/libraw.la")
        .current_dir(&src);
    run(&mut make, "build LibRaw");

    let built = src.join("lib").join(".libs").join("libraw.a");
    if !built.exists() {
        panic!("LibRaw build did not produce {}", built.display());
    }
    std::fs::copy(&built, &lib)
        .unwrap_or_else(|e| panic!("failed to copy LibRaw static library: {e}"));
    std::fs::write(&patch_marker, b"d270dbf557ff1f68757e1b93a84b91c3c1a13ce7\n")
        .unwrap_or_else(|e| panic!("failed to write LibRaw patch marker: {e}"));
    src
}

/// Apply LibRaw commit d270dbf (CVE-2026-135167): mask the Huffman table
/// index in the Sony YCC/lossless-JPEG decoder.
fn apply_libraw_patches(src: &Path) {
    let header = src.join("internal").join("losslessjpeg.h");
    patch_file(
        &header,
        "\tuint32_t nbits;\n    std::vector<uint32_t> hufftable;",
        "\tuint32_t nbits;\n\tuint32_t mask;\n    std::vector<uint32_t> hufftable;",
        "HuffTable mask field",
    );
    patch_file(
        &header,
        "uint32_t huffdata = hufftable[code];",
        "uint32_t huffdata = hufftable[code & mask];",
        "HuffTable masked lookup",
    );

    let decoder = src.join("src").join("decompressors").join("losslessjpeg.cpp");
    patch_file(
        &decoder,
        "\thufftable.resize( size_t(1ULL << nbits));",
        "\tmask = (1U << nbits)-1;\n\thufftable.resize( size_t(1ULL << nbits));",
        "HuffTable mask initialization",
    );
}

fn patch_file(path: &Path, from: &str, to: &str, what: &str) {
    let text = std::fs::read_to_string(path)
        .unwrap_or_else(|e| panic!("failed to read {} for {what}: {e}", path.display()));
    if text.contains(to) {
        return; // already patched
    }
    if !text.contains(from) {
        panic!(
            "LibRaw patch {what} failed: expected snippet not found in {}",
            path.display()
        );
    }
    let updated = text.replacen(from, to, 1);
    std::fs::write(path, updated)
        .unwrap_or_else(|e| panic!("failed to write patched {}: {e}", path.display()));
}

fn ensure_libjpeg(out_dir: &Path) -> PathBuf {
    let src = out_dir.join(format!("libjpeg-turbo-{LIBJPEG_VERSION}"));
    let build = src.join("build");
    let lib = build.join("libturbojpeg.a");
    if lib.exists() {
        return src;
    }

    let archive = out_dir.join(format!("libjpeg-turbo-{LIBJPEG_VERSION}.tar.gz"));
    fetch_and_verify(LIBJPEG_URL, &archive, LIBJPEG_SHA256);
    if !src.exists() {
        extract(&archive, out_dir);
    }
    if !src.exists() {
        panic!("libjpeg-turbo archive did not extract to {}", src.display());
    }
    std::fs::create_dir_all(&build)
        .unwrap_or_else(|e| panic!("failed to create libjpeg-turbo build dir: {e}"));

    let mut configure = Command::new("cmake");
    configure
        .arg("-G")
        .arg("Unix Makefiles")
        .arg("..")
        .arg("-DENABLE_STATIC=1")
        .arg("-DENABLE_SHARED=0")
        .arg("-DWITH_TURBOJPEG=1")
        .arg("-DWITH_SIMD=1")
        .arg("-DCMAKE_POLICY_VERSION_MINIMUM=3.5")
        .arg("-DCMAKE_BUILD_TYPE=Release")
        .current_dir(&build);
    run(&mut configure, "configure libjpeg-turbo");

    let mut build_cmd = Command::new("make");
    build_cmd
        .arg(format!("-j{}", jobs()))
        .arg("turbojpeg-static")
        .current_dir(&build);
    run(&mut build_cmd, "build libjpeg-turbo");

    if !lib.exists() {
        panic!("libjpeg-turbo build did not produce {}", lib.display());
    }
    src
}

fn fetch_and_verify(url: &str, archive: &Path, expected_sha256: &str) {
    if archive.exists() {
        if verify_sha256(archive, expected_sha256).is_ok() {
            return;
        }
        let _ = std::fs::remove_file(archive);
    }

    let file_name = archive
        .file_name()
        .and_then(|n| n.to_str())
        .unwrap_or("download.tar.gz");
    let tmp = archive.with_file_name(format!("{file_name}.partial"));
    let _ = std::fs::remove_file(&tmp);

    let status = Command::new("curl")
        .args([
            "-fsSL",
            "--proto",
            "=https",
            "--proto-redir",
            "=https",
            "--connect-timeout",
            "30",
            "--retry",
            "3",
            "--retry-delay",
            "2",
            "-o",
        ])
        .arg(&tmp)
        .arg(url)
        .status()
        .unwrap_or_else(|e| panic!("failed to run curl for {url}: {e}"));
    if !status.success() {
        let _ = std::fs::remove_file(&tmp);
        panic!("failed to download {url}");
    }

    if let Err(e) = verify_sha256(&tmp, expected_sha256) {
        let _ = std::fs::remove_file(&tmp);
        panic!("{e}");
    }
    if let Err(e) = std::fs::rename(&tmp, archive) {
        let _ = std::fs::remove_file(&tmp);
        panic!("failed to move downloaded archive into place: {e}");
    }
}

fn verify_sha256(archive: &Path, expected_sha256: &str) -> Result<(), String> {
    let output = Command::new("sha256sum")
        .arg(archive)
        .output()
        .map_err(|e| format!("failed to run sha256sum: {e}"))?;
    if !output.status.success() {
        return Err(format!(
            "sha256sum failed for {}: {}",
            archive.display(),
            String::from_utf8_lossy(&output.stderr)
        ));
    }
    let actual = String::from_utf8_lossy(&output.stdout)
        .split_whitespace()
        .next()
        .unwrap_or("")
        .to_string();
    if actual != expected_sha256 {
        return Err(format!(
            "checksum mismatch for {}: expected {}, got {}",
            archive.display(),
            expected_sha256,
            actual
        ));
    }
    Ok(())
}

fn extract(archive: &Path, out_dir: &Path) {
    let status = Command::new("tar")
        .arg("-xzf")
        .arg(archive)
        .arg("-C")
        .arg(out_dir)
        .status()
        .unwrap_or_else(|e| panic!("failed to run tar: {e}"));
    if !status.success() {
        panic!("failed to extract {}", archive.display());
    }
}

fn run(command: &mut Command, what: &str) {
    let output = command
        .output()
        .unwrap_or_else(|e| panic!("failed to start {what}: {e}"));
    if !output.status.success() {
        panic!(
            "{what} failed\nstdout:\n{}\nstderr:\n{}",
            String::from_utf8_lossy(&output.stdout),
            String::from_utf8_lossy(&output.stderr)
        );
    }
}

fn jobs() -> usize {
    let jobs = env::var("CARGO_BUILD_JOBS")
        .ok()
        .and_then(|v| v.parse::<usize>().ok())
        .filter(|n| *n > 0)
        .unwrap_or_else(|| {
            std::thread::available_parallelism()
                .map(|n| n.get())
                .unwrap_or(1)
        });
    jobs.clamp(1, 8)
}
