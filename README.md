# PHP Image Proxy

Serves local images resized to the requested width and encoded as JPEG, WebP, or AVIF, depending on client preferences and available GD codecs.

## Requirements and setup

- PHP with the GD and EXIF extensions. CI targets PHP 8.2 through 8.6.
- GD support for the source and output formats you intend to use.

### Quick start

1. Place the project on your web server and copy `config.local.example.php` to `config.local.php`.
2. Set `$path` in `config.local.php` to the absolute path of an existing image directory. Adjust `$cached_widths` and `$max_source_pixels` if needed.
3. Give PHP read access to that directory. If caching is enabled, PHP must also be able to create and write its `cache` subdirectory.
4. Configure your server using the [production deployment](#production-deployment) instructions below.
5. Request `https://images.example.com/example.jpg?w=600`, replacing the hostname and image path with your own.

`config.local.php` is required and ignored by Git.

Existing installations should back up their `config.inc.php` before updating and transfer their settings into `config.local.php`. If a local configuration already exists, merge the settings into it. `config.inc.php` is no longer used.

### Production deployment

Use a dedicated virtual host and route image requests to `index.php`. Keep the image directory outside the web document root, block external requests to `/cache/`, and allow only trusted processes to modify the image and cache directories. The proxy has no authentication: anyone who can reach it can request images in the configured directory if they know or discover their paths. Do not configure it to serve private images.

In the production PHP configuration, set `display_errors=Off`, `display_startup_errors=Off`, and `log_errors=On`. These settings must be in PHP's configuration to cover errors before application code runs.

**Apache 2.4:** Set the dedicated virtual host's document root to the project directory and configure a PHP handler for `index.php`. Enable `mod_rewrite` and set `AllowOverride FileInfo Options=Indexes,MultiViews,FollowSymLinks` for that directory so the supplied [`.htaccess`](.htaccess) can apply its rules.

**Nginx with PHP-FPM:** Copy [`nginx.conf.example`](nginx.conf.example) to your Nginx configuration, replace the hostname, project paths, and PHP-FPM socket, and enable the server configuration. Nginx does not read `.htaccess`.

Configure HTTPS at the server or a trusted reverse proxy. The Nginx example listens over HTTP for brevity. Verify that requests for image paths reach the proxy, `/cache/` is blocked, and project files and source images cannot be downloaded directly. Do not add a generic static-file or PHP handler that bypasses these routes. If Apache ignores `.htaccess`, its protections do not apply; confirm the override is active before exposing the server.

For local development only, you can instead run `php -S 127.0.0.1:8080 index.php` from the project directory and request `http://127.0.0.1:8080/example.jpg?w=600`. PHP's built-in server is not intended for production.

## Image requests

Request an image by its path relative to the configured image directory, for example `/photos/example.jpg`. The proxy reads JPEG, GIF, PNG, BMP, WebP, and AVIF sources when the corresponding GD decoder is available. It preserves the aspect ratio and never enlarges an image beyond its source width.
Animated GIFs are output as still images.

### URL parameters

| Parameter | Meaning |
| --- | --- |
| `w` | Requested output width in pixels. Overrides all other width calculations. |
| `vw` | Viewport width in CSS pixels. Overrides `Sec-CH-Viewport-Width`. |
| `dpr` | Device pixel ratio; may be fractional, including values below 1. Overrides `Sec-CH-DPR`. |
| `p` | Percentage of the viewport width to use, such as `50` for half the viewport. Defaults to `100`. |

`w`, `vw`, and `p` must be positive integers; `dpr` must be a positive finite number. Invalid supplied parameters or supported hint values return HTTP 400, even when another value would otherwise override them.

Width is selected in this order:

1. If `w` is supplied, use it.
2. Otherwise, if `Sec-CH-Width` is supplied, use it directly.
3. Otherwise, use `ceil(viewport width × DPR × p / 100)`, where `vw` overrides `Sec-CH-Viewport-Width` and `dpr` overrides `Sec-CH-DPR`. DPR defaults to 1.
4. If there is no viewport width, use 300 pixels; `dpr` and `p` alone do not change this default.

The resulting width is then adjusted for the configured cache buckets and limited to the source width, as described below. For example, `/photos/example.jpg?vw=800&dpr=1.5&p=50` requests 600 pixels before these limits. `/photos/example.jpg?w=600` requests 600 pixels directly.

### Responsive images

Use `srcset` and `sizes` to let the browser choose an appropriate image width, including in browsers that do not send Client Hints:

```html
<img src="/photos/example.jpg?w=600"
     srcset="/photos/example.jpg?w=300 300w,
             /photos/example.jpg?w=600 600w,
             /photos/example.jpg?w=1200 1200w"
     sizes="(min-width: 600px) 600px, 100vw"
     style="width: 100%; max-width: 600px; height: auto"
     alt="Example">
```

The browser uses `sizes` and the device's pixel density to select a candidate. The explicit `w` values override Client Hint sizing. Adjust `sizes` and the CSS to match your layout.

Each `w` descriptor must match the actual width returned by the proxy. This example assumes the source is at least 1200 pixels wide and `$cached_widths` contains the default 300, 600, and 1200 pixel buckets. For smaller sources or different buckets, choose candidates that match the resulting widths; the proxy rounds requests to cache buckets and never enlarges the source.

### Client Hints

The proxy requests `Sec-CH-Viewport-Width`, `Sec-CH-Width`, and `Sec-CH-DPR` using `Accept-CH`. `Sec-CH-Viewport-Width` is a viewport width in CSS pixels; `Sec-CH-Width` is a requested image width in physical pixels and already accounts for DPR. When `Sec-CH-Width` or `w` is used, `dpr` and `p` do not scale it.

For browsers to send these hints:

1. Serve the page and proxy over HTTPS. Client Hints are experimental and browser support and privacy settings vary; browsers may omit them.
2. Send the following response header on the **HTML page**, so the browser can opt in before requesting images. The proxy also sends it, but that response may arrive too late for the first image request.

   ```http
   Accept-CH: Sec-CH-Viewport-Width, Sec-CH-Width, Sec-CH-DPR
   ```

3. For an image proxy on a different origin, delegate the hints in the page's response headers, replacing the example origin with the actual proxy origin:

   ```http
   Permissions-Policy: ch-viewport-width=(self "https://images.example.com"), ch-width=(self "https://images.example.com"), ch-dpr=(self "https://images.example.com")
   ```

4. Give images an accurate `sizes` attribute to help a supporting browser determine `Sec-CH-Width`, and use CSS or HTML sizing to control their displayed dimensions. The proxy does not set density metadata to size images in the page.

   ```html
   <img src="https://images.example.com/photos/example.jpg"
        sizes="(min-width: 800px) 800px, 100vw"
        style="width: 100%; max-width: 800px; height: auto"
        alt="Example">
   ```

Configure these headers in the server or application that serves the HTML page; proxy responses cannot configure another origin's page. Ensure intermediaries forward the hints and honor `Vary`. Check the image request headers in browser developer tools to confirm what is actually sent. If hints are unavailable, use URL parameters or the 300-pixel default; responsive `srcset` is another option.

See [MDN's Client Hints guide](https://developer.mozilla.org/en-US/docs/Web/HTTP/Guides/Client_hints) and the [responsive image hints specification](https://wicg.github.io/responsive-image-client-hints/) for browser and delegation details.

### Format and metadata

The `Accept` request header selects JPEG, WebP, or AVIF based on supported formats, media ranges, and quality values. A format explicitly marked `q=0` is excluded. Without `Accept`, the proxy uses JPEG; if no available format is acceptable, it returns HTTP 406. Encoding quality is fixed at 82 for JPEG, 80 for WebP, and 65 for AVIF.

JPEG EXIF orientation is applied before resizing. Generated images are decoded and re-encoded with GD, rather than copying source EXIF, GPS, IPTC, or XMP metadata. Information visible in the image pixels remains. WebP and AVIF output preserves transparency; JPEG does not support it.

## Limits and caching

`$max_source_pixels` limits source images to 25 megapixels by default, before decoding. Larger images receive a 403 response. Adjust the limit for your available memory and source images.

`$cached_widths` should contain positive widths in ascending order. Requests use the next configured width, capped at the largest width and the source width. Set it to an empty array to disable server-side caching and its width cap; the source-width limit still applies.

Cache files are published atomically under the image directory and keyed by the canonical source path and modification time. Old versions and source generations are not removed automatically; monitor disk usage and remove obsolete files as needed. Replacing an image while preserving its timestamp may retain stale output.

Successful image responses send `Cache-Control: max-age=604800, public`, `ETag`, `Last-Modified`, and `Vary` for `Accept` and the supported Client Hints. A matching `If-None-Match` returns HTTP 304. The `Last-Modified` header exposes the source file's modification time.

If a cache miss cannot be written, the proxy logs an error and returns HTTP 500 rather than serving an uncached image. Error responses send `Cache-Control: no-store` when their status is known before response headers are sent. Existing readable cache entries can still be served.

## Tests

Run `php tests/functional.php`. The tests require GD, EXIF, `proc_open`, and loopback network access. AVIF-specific cases run only when the AVIF encoder is available; CI has a separate job that builds GD with AVIF support and requires those cases to run.

## License and security

This project is available under the [MIT License](LICENSE). See [SECURITY.md](SECURITY.md) for private vulnerability reporting.
