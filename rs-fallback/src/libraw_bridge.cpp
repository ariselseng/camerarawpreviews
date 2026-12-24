// Minimal LibRaw bridge for rs-fallback.
//
// Keeps LibRaw parameters and error handling in C++ and exposes a tiny C ABI
// to Rust. The decoded RGB buffer is copied out, but the LibRaw handle stays
// alive until the caller has written the JPEG preview: this preserves the old
// behaviour where a teardown crash after the output was written still yields a
// usable preview.

#include "libraw/libraw.h"
#include "turbojpeg.h"

#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <exception>
#include <string>

struct crp_libraw_result {
  void* handle;
  unsigned char* pixels;
  size_t length;
  int width;
  int height;
};

static void set_error_text(char* err, size_t err_len, const char* msg) {
  if (!err || err_len == 0) return;
  std::strncpy(err, msg, err_len - 1);
  err[err_len - 1] = '\0';
}

static void set_error(char* err, size_t err_len, const std::string& msg) {
  set_error_text(err, err_len, msg.c_str());
}

extern "C" int crp_libraw_develop(const char* input_path,
                                  struct crp_libraw_result* out,
                                  char* err,
                                  size_t err_len) {
  if (err && err_len > 0) err[0] = '\0';
  if (!out) {
    set_error(err, err_len, "Invalid output pointer");
    return 5;
  }
  std::memset(out, 0, sizeof(*out));
  if (!input_path || input_path[0] == '\0') {
    set_error(err, err_len, "Failed to open file: Invalid input path");
    return 1;
  }

  libraw_data_t* raw = libraw_init(0);
  if (!raw) {
    set_error(err, err_len, "Failed to initialize LibRaw");
    return 5;
  }

  try {
    raw->params.output_bps = 8;
    raw->params.output_color = 1;
    raw->params.use_camera_wb = 1;
    raw->params.no_auto_bright = 0;
    raw->params.use_camera_matrix = 1;
    raw->params.half_size = 1;

    // Keep LibRaw's defaults (including CONVERTFLOAT_TO_INT for float DNGs)
    // and preserve the options the old wrapper actually enabled, named per
    // LibRaw 0.22.3 instead of the old shifted numeric constants.
    raw->rawparams.options |= LIBRAW_RAWOPTIONS_CONVERTFLOAT_TO_INT;
    raw->rawparams.options |= LIBRAW_RAWOPTIONS_DNG_STAGE3;
    raw->rawparams.options |= LIBRAW_RAWOPTIONS_DNG_DISABLEWBADJUST;
    raw->rawparams.options |= LIBRAW_RAWOPTIONS_PROVIDE_NONSTANDARD_WB;
    raw->rawparams.options |= LIBRAW_RAWOPTIONS_CHECK_THUMBNAILS_KNOWN_VENDORS;
    // Stay below the worker's 2 GiB address-space limit and fail cleanly.
    raw->rawparams.max_raw_memory_mb = 1024;

    int ret = libraw_open_file(raw, input_path);
    if (ret != LIBRAW_SUCCESS) {
      set_error(err, err_len, std::string("Failed to open file: ") + libraw_strerror(ret));
      libraw_close(raw);
      return 1;
    }

    ret = libraw_unpack(raw);
    if (ret != LIBRAW_SUCCESS) {
      set_error(err, err_len, std::string("Failed to unpack RAW data: ") + libraw_strerror(ret));
      libraw_close(raw);
      return 2;
    }

    ret = libraw_dcraw_process(raw);
    if (ret != LIBRAW_SUCCESS) {
      set_error(err, err_len, std::string("Failed to process image: ") + libraw_strerror(ret));
      libraw_close(raw);
      return 3;
    }

    int errcode = 0;
    libraw_processed_image_t* image = libraw_dcraw_make_mem_image(raw, &errcode);
    if (!image) {
      set_error(err, err_len, std::string("Failed to generate image data: ") +
                               libraw_strerror(errcode ? errcode : LIBRAW_UNSPECIFIED_ERROR));
      libraw_close(raw);
      return 4;
    }

    if (image->type != LIBRAW_IMAGE_BITMAP || image->colors != 3 || image->bits != 8) {
      set_error(err, err_len, "Unsupported image format");
      libraw_dcraw_clear_mem(image);
      libraw_close(raw);
      return 3;
    }

    const int width = static_cast<int>(image->width);
    const int height = static_cast<int>(image->height);
    const size_t length = static_cast<size_t>(width) * static_cast<size_t>(height) * 3;
    if (width <= 0 || height <= 0 || length == 0 ||
        static_cast<size_t>(image->data_size) < length) {
      set_error(err, err_len, "Failed to generate image data: invalid image buffer");
      libraw_dcraw_clear_mem(image);
      libraw_close(raw);
      return 4;
    }

    unsigned char* copy = static_cast<unsigned char*>(std::malloc(length));
    if (!copy) {
      set_error(err, err_len, "Failed to allocate image buffer");
      libraw_dcraw_clear_mem(image);
      libraw_close(raw);
      return 4;
    }
    std::memcpy(copy, image->data, length);
    libraw_dcraw_clear_mem(image);

    out->handle = raw;
    out->pixels = copy;
    out->length = length;
    out->width = width;
    out->height = height;
    return 0;
  } catch (const std::exception& e) {
    char msg[256];
    std::snprintf(msg, sizeof(msg), "Exception occurred: %s", e.what());
    set_error_text(err, err_len, msg);
    libraw_close(raw);
    return 5;
  } catch (...) {
    set_error_text(err, err_len, "Unknown exception occurred");
    libraw_close(raw);
    return 5;
  }
}

static void cleanup_tjpeg(tjhandle compressor, unsigned char* jpeg_buf) {
  if (jpeg_buf) tjFree(jpeg_buf);
  if (compressor) tjDestroy(compressor);
}

extern "C" int crp_encode_jpeg(const unsigned char* pixels,
                               size_t pixels_len,
                               int width,
                               int height,
                               const char* output_path,
                               char* err,
                               size_t err_len) {
  if (err && err_len > 0) err[0] = '\0';
  tjhandle compressor = nullptr;
  unsigned char* jpeg_buf = nullptr;
  FILE* out = nullptr;
  bool created = false;
  try {
    if (!pixels || !output_path || width <= 0 || height <= 0) {
      set_error_text(err, err_len, "Failed to convert to JPEG: invalid image");
      return 4;
    }
    const size_t expected_len =
        static_cast<size_t>(width) * static_cast<size_t>(height) * 3;
    if (pixels_len < expected_len) {
      set_error_text(err, err_len, "Failed to convert to JPEG: invalid image buffer");
      return 4;
    }

    compressor = tjInitCompress();
    if (!compressor) {
      set_error_text(err, err_len, "Failed to convert to JPEG: cannot init compressor");
      return 4;
    }

    unsigned long jpeg_size = 0;
    int rc = tjCompress2(compressor,
                         const_cast<unsigned char*>(pixels),
                         width,
                         0,
                         height,
                         TJPF_RGB,
                         &jpeg_buf,
                         &jpeg_size,
                         TJSAMP_444,
                         75,
                         TJFLAG_FASTDCT);
    if (rc != 0 || !jpeg_buf || jpeg_size == 0) {
      std::string msg = "Failed to convert to JPEG";
      const char* detail = tjGetErrorStr2(compressor);
      if (detail && detail[0] != '\0') {
        msg += ": ";
        msg += detail;
      }
      set_error(err, err_len, msg);
      cleanup_tjpeg(compressor, jpeg_buf);
      return 4;
    }

    out = std::fopen(output_path, "wb");
    if (!out) {
      set_error_text(err, err_len, "Failed to convert to JPEG: cannot open output file");
      cleanup_tjpeg(compressor, jpeg_buf);
      return 4;
    }
    created = true;
    const size_t expected_size = static_cast<size_t>(jpeg_size);
    size_t written = std::fwrite(jpeg_buf, 1, expected_size, out);
    int close_rc = std::fclose(out);
    out = nullptr;
    cleanup_tjpeg(compressor, jpeg_buf);
    compressor = nullptr;
    jpeg_buf = nullptr;
    if (written != expected_size || close_rc != 0) {
      std::remove(output_path);
      created = false;
      set_error_text(err, err_len, "Failed to convert to JPEG: write error");
      return 4;
    }
    return 0;
  } catch (const std::exception&) {
    if (out) std::fclose(out);
    cleanup_tjpeg(compressor, jpeg_buf);
    if (created && output_path) std::remove(output_path);
    set_error_text(err, err_len, "Failed to convert to JPEG: exception");
    return 4;
  } catch (...) {
    if (out) std::fclose(out);
    cleanup_tjpeg(compressor, jpeg_buf);
    if (created && output_path) std::remove(output_path);
    set_error_text(err, err_len, "Failed to convert to JPEG: unknown exception");
    return 4;
  }
}

extern "C" void crp_libraw_release(struct crp_libraw_result* out) {
  if (!out) return;
  if (out->pixels) {
    std::free(out->pixels);
    out->pixels = nullptr;
  }
  if (out->handle) {
    libraw_close(static_cast<libraw_data_t*>(out->handle));
    out->handle = nullptr;
  }
  out->length = 0;
  out->width = 0;
  out->height = 0;
}
