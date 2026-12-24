//! Minimal safe wrapper around LibRaw for preview rendering.

use std::ffi::{CStr, CString};
use std::os::raw::{c_char, c_int, c_void};
use std::path::Path;
use std::ptr;

/// RAW extensions this CLI accepts. Union of the previous raw_preview_rs raw
/// list and the RAW types registered by the Nextcloud app.
const RAW_EXTENSIONS: &[&str] = &[
    "raw", "cr2", "cr3", "crw", "nef", "nrw", "dng", "arw", "sr2", "srf", "raf", "rw2", "rwl",
    "orf", "ori", "pef", "ptx", "srw", "3fr", "fff", "mef", "mrw", "x3f", "dcr", "kdc", "iiq",
    "gpr", "cap", "erf", "mdc", "mos", "r3d",
];

pub fn is_supported_raw_path(path: &str) -> bool {
    let ext = Path::new(path)
        .extension()
        .and_then(|e| e.to_str())
        .map(|e| e.to_ascii_lowercase());
    ext.as_deref().is_some_and(|e| RAW_EXTENSIONS.contains(&e))
}

#[repr(C)]
struct CrpLibrawResult {
    handle: *mut c_void,
    pixels: *mut u8,
    length: usize,
    width: c_int,
    height: c_int,
}

unsafe extern "C" {
    fn crp_libraw_develop(
        input_path: *const c_char,
        out: *mut CrpLibrawResult,
        err: *mut c_char,
        err_len: usize,
    ) -> c_int;
    fn crp_libraw_release(out: *mut CrpLibrawResult);
    fn crp_encode_jpeg(
        pixels: *const u8,
        pixels_len: usize,
        width: c_int,
        height: c_int,
        output_path: *const c_char,
        err: *mut c_char,
        err_len: usize,
    ) -> c_int;
}

/// A decoded RGB image plus the live LibRaw handle.
///
/// The handle is released in `Drop`, i.e. after the caller has written the
/// JPEG output, matching the previous fallback's teardown behaviour.
pub struct RawPreview {
    result: CrpLibrawResult,
}

impl RawPreview {
    pub fn open(input_path: &str) -> Result<Self, String> {
        let c_path = CString::new(input_path).map_err(|_| "Invalid input path".to_string())?;
        let mut result = CrpLibrawResult {
            handle: ptr::null_mut(),
            pixels: ptr::null_mut(),
            length: 0,
            width: 0,
            height: 0,
        };
        let mut err = [0 as c_char; 512];

        let code = unsafe {
            crp_libraw_develop(
                c_path.as_ptr(),
                &mut result,
                err.as_mut_ptr(),
                err.len(),
            )
        };
        if code != 0 {
            let msg = unsafe { CStr::from_ptr(err.as_ptr()) }
                .to_string_lossy()
                .into_owned();
            let msg = if msg.is_empty() {
                "Unknown LibRaw error".to_string()
            } else {
                msg
            };
            return Err(format!("LibRaw Error {}: {}", code, msg));
        }

        Ok(Self { result })
    }

    pub fn width(&self) -> u32 {
        self.result.width as u32
    }

    pub fn height(&self) -> u32 {
        self.result.height as u32
    }

    pub fn pixels(&self) -> &[u8] {
        if self.result.pixels.is_null() || self.result.length == 0 {
            return &[];
        }
        unsafe { std::slice::from_raw_parts(self.result.pixels, self.result.length) }
    }
}

impl Drop for RawPreview {
    fn drop(&mut self) {
        unsafe { crp_libraw_release(&mut self.result) };
    }
}

/// Render a RAW file to a JPEG file using the same LibRaw settings,
/// TurboJPEG encoder and JPEG settings (quality 75, 4:4:4, fast DCT) as the
/// previous fallback. SIMD is enabled in libjpeg-turbo (SSE/AVX on x86_64,
/// NEON on aarch64).
pub fn render_raw_to_jpeg_file(input_path: &str, output_path: &str) -> Result<(), String> {
    if !is_supported_raw_path(input_path) {
        let filename = Path::new(input_path)
            .file_name()
            .and_then(|n| n.to_str())
            .unwrap_or(input_path);
        return Err(format!(
            "Unsupported file format: '{}'. Supported formats include RAW files (CR2, CR3, NEF, ARW, etc.)",
            filename
        ));
    }

    let preview = RawPreview::open(input_path)?;
    let width = preview.width();
    let height = preview.height();
    if width > c_int::MAX as u32 || height > c_int::MAX as u32 {
        return Err("Invalid image dimensions from LibRaw".to_string());
    }
    let pixels = preview.pixels();
    let expected_len = (width as usize)
        .checked_mul(height as usize)
        .and_then(|n| n.checked_mul(3))
        .ok_or_else(|| "Image dimensions overflow".to_string())?;
    if expected_len == 0 || pixels.len() < expected_len {
        return Err("Invalid image buffer from LibRaw".to_string());
    }

    let c_out = CString::new(output_path).map_err(|_| "Invalid output path".to_string())?;
    let mut err = [0 as c_char; 512];

    let code = unsafe {
        crp_encode_jpeg(
            pixels.as_ptr(),
            pixels.len(),
            width as c_int,
            height as c_int,
            c_out.as_ptr(),
            err.as_mut_ptr(),
            err.len(),
        )
    };
    if code != 0 {
        let msg = unsafe { CStr::from_ptr(err.as_ptr()) }
            .to_string_lossy()
            .into_owned();
        let msg = if msg.is_empty() {
            "Failed to convert to JPEG".to_string()
        } else {
            msg
        };
        return Err(format!("LibRaw Error {}: {}", code, msg));
    }

    // Write happened before RawPreview::drop releases the LibRaw handle.
    drop(preview);
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::{is_supported_raw_path, render_raw_to_jpeg_file};
    use std::path::Path;

    #[test]
    fn accepts_known_raw_extensions_case_insensitively() {
        assert!(is_supported_raw_path("photo.CR2"));
        assert!(is_supported_raw_path("/tmp/scan.NEF"));
        assert!(is_supported_raw_path("image.dng"));
        assert!(is_supported_raw_path("frame.3FR"));
    }

    #[test]
    fn rejects_non_raw_extensions() {
        assert!(!is_supported_raw_path("document.txt"));
        assert!(!is_supported_raw_path("photo.jpg"));
        assert!(!is_supported_raw_path("scan.tiff"));
        assert!(!is_supported_raw_path("no-extension"));
    }

    #[test]
    fn renders_kdc_fixture_to_complete_jpeg() {
        let fixture = Path::new(env!("CARGO_MANIFEST_DIR"))
            .join("../tests/fixtures/RAW_KODAK_DC50.KDC");
        if !fixture.is_file() {
            eprintln!(
                "skipping KDC render test: fixture not found at {}",
                fixture.display()
            );
            return;
        }

        let out = tempfile::Builder::new()
            .suffix(".jpg")
            .tempfile()
            .expect("create temp output");
        let out_path = out.path().to_str().expect("utf-8 temp path");
        render_raw_to_jpeg_file(fixture.to_str().expect("utf-8 fixture path"), out_path)
            .expect("KDC fixture should render");

        let bytes = std::fs::read(out.path()).expect("read rendered JPEG");
        assert!(bytes.len() > 10_000, "unexpectedly small KDC preview");
        assert!(
            crate::is_complete_jpeg(&bytes),
            "rendered KDC preview must be a complete JPEG"
        );
    }
}
