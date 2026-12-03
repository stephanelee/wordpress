"""Run with ORCHARD_TEST_SITE=disposable python3 delivery-regressions.py /path/to/test-wordpress."""
import os
from email.parser import BytesParser
from pathlib import Path
import subprocess
import sys
import tempfile

if os.environ.get("ORCHARD_TEST_SITE") != "disposable":
    sys.exit("A disposable installation with Orchard Page Cache active is required.")

site = Path(sys.argv[1]).resolve()
ua = ("Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 "
      "(KHTML, like Gecko) Version/27.2 Mobile/15E148 Safari/604.1")
bootstrap = """<?php
define( 'WP_CACHE', true );
define( 'WP_USE_THEMES', true );
define( 'ORCHARD_CACHE_DIR', __DIR__ );
require_once getenv( 'ORCHARD_WP' ) . '/wp-includes/plugin.php';
add_filter( 'pre_option_home', static function () { return 'https://orchard.invalid'; } );
add_filter( 'pre_http_request', static function () { return new WP_Error( 'offline' ); } );
add_filter( 'pre_option_orchard_page_cache_settings', static function () {
    return array(
        'early' => 1, 'early_paths' => '/', 'edge' => 0, 'preload' => 0, 'recent_warm' => 0,
        'ttl' => 0, 'browser_ttl' => 60, 'media' => 1, 'lazy_images' => 1, 'fixed_skip' => 0, 'image_mode' => 'observer',
    );
} );
add_action( 'muplugins_loaded', static function () {
    if ( getenv( 'ORCHARD_CASE' ) === 'status' ) {
        http_response_code( 503 );
    }
    if ( getenv( 'ORCHARD_CASE' ) !== 'normal' ) {
        require WP_PLUGIN_DIR . '/orchard-page-cache/early.php';
    }
    if ( getenv( 'ORCHARD_CASE' ) === 'status' ) {
        echo 'Maintenance window';
        exit;
    }
} );
add_action( 'template_redirect', static function () { header( 'Vary: Accept-Encoding' ); } );
add_filter( 'template_include', static function () { return __DIR__ . '/template.php'; }, PHP_INT_MAX );
require getenv( 'ORCHARD_WP' ) . '/wp-blog-header.php';
"""
template = '<html><head><title>Fixture</title></head><body><img src="/apple.png"></html>'


def response(script, case):
    env = dict(os.environ, REDIRECT_STATUS="200", REQUEST_METHOD="GET", REQUEST_URI="/",
               SCRIPT_NAME="/index.php", SCRIPT_FILENAME=str(script), DOCUMENT_ROOT=str(site),
               HTTP_HOST="orchard.invalid", SERVER_NAME="orchard.invalid", SERVER_PORT="443",
               HTTPS="on", HTTP_ACCEPT="text/html", HTTP_USER_AGENT=ua, SERVER_PROTOCOL="HTTP/1.1",
               ORCHARD_WP=str(site), ORCHARD_CASE=case)
    result = subprocess.run(["php-cgi"], env=env, stdout=subprocess.PIPE, check=True)
    headers, body = result.stdout.split(b"\r\n\r\n", 1)
    return BytesParser().parsebytes(headers), body


with tempfile.TemporaryDirectory() as work:
    script = Path(work, "index.php")
    script.write_text(bootstrap)
    Path(work, "template.php").write_text(template)
    for case, state in (("normal", "MISS"), ("normal", "HIT"), ("early", "EARLY-HIT")):
        headers, body = response(script, case)
        assert headers["X-Orchard-Cache"] == state, (case, headers, body[:180])
        vary = {v.strip().lower() for h in headers.get_all("Vary", []) for v in h.split(",")}
        assert {"accept-encoding", "cookie", "authorization"} <= vary, vary
        assert headers["Cache-Control"] == "private, max-age=60"
        assert b'data-orchard-src="/apple.png"' in body
        assert body.count(b"video.js") == 1 and body.index(b"video.js") < body.index(b"</html>")
    headers, body = response(script, "status")
    assert headers["Status"].startswith("503") and body == b"Maintenance window", (headers, body[:180])
print("CGI checks passed for MISS, HIT, EARLY-HIT, browser headers, omitted body tag and maintenance status.")
