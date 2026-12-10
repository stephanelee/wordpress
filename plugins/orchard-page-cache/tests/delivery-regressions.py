"""Run with ORCHARD_TEST_SITE=disposable python3 delivery-regressions.py /path/to/test-wordpress."""
from html.parser import HTMLParser
import os
import shutil
import time
from concurrent.futures import ThreadPoolExecutor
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
if ( getenv( 'ORCHARD_CASE' ) === 'stream' ) {
    add_filter( 'wp_should_output_buffer_template_for_enhancement', '__return_false' );
}
if ( getenv( 'ORCHARD_CASE' ) === 'baseline' ) {
    add_filter( 'pre_option_active_plugins', static function () { return array(); } );
}
add_filter( 'pre_option_home', static function () { return 'https://orchard.invalid'; } );
add_filter( 'pre_http_request', static function () { return new WP_Error( 'offline' ); } );
add_action( 'plugins_loaded', static function () {
    add_filter( 'locale', static function ( $locale ) {
        return 0 === strpos( (string) ( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '' ), 'fr' ) ? 'fr_FR' : $locale;
    } );
} );
add_filter( 'pre_option_orchard_page_cache_settings', static function () {
    if ( getenv( 'ORCHARD_CASE' ) === 'profile' ) { return false; }
    return array(
        'early' => 1, 'early_paths' => '/', 'edge' => 0, 'preload' => 0, 'recent_warm' => 0,
        'ttl' => 0, 'browser_ttl' => 60, 'media' => 1, 'lazy_images' => 1, 'fixed_skip' => 0, 'image_mode' => 'observer',
    );
} );
add_action( 'muplugins_loaded', static function () {
    if ( getenv( 'ORCHARD_CASE' ) === 'status' ) {
        http_response_code( 503 );
    }
    if ( in_array( getenv( 'ORCHARD_CASE' ), array( 'early', 'status' ), true ) ) {
        require WP_PLUGIN_DIR . '/orchard-page-cache/early.php';
    }
    if ( getenv( 'ORCHARD_CASE' ) === 'status' ) {
        echo 'Maintenance window';
        exit;
    }
} );
add_action( 'pre_get_posts', static function ( $query ) {
    if ( $query->is_main_query() && in_array( getenv( 'ORCHARD_CASE' ), array( 'listing', 'overlap' ), true ) ) {
        $query->set( 'post_type', 'orchard_internal' );
        $query->set( 'meta_query', array( array( 'key' => 'orchard_featured', 'value' => 'yes' ) ) );
    }
} );
add_action( 'wp', static function () {
    if ( getenv( 'ORCHARD_CASE' ) === 'profile' ) { orchard_page_cache_apply_profile(); }
    if ( getenv( 'ORCHARD_CASE' ) === 'overlap' ) { update_post_meta( (int) getenv( 'ORCHARD_RECORD' ), 'orchard_featured', 'yes' ); }
    if ( in_array( getenv( 'ORCHARD_CASE' ), array( 'draft-read', 'draft-overlap' ), true ) ) {
        $GLOBALS['orchard_fixture_hours'] = get_post_meta( (int) getenv( 'ORCHARD_DRAFT' ), 'opening_hours', true );
    }
    if ( getenv( 'ORCHARD_CASE' ) === 'draft-overlap' ) { update_post_meta( (int) getenv( 'ORCHARD_DRAFT' ), 'opening_hours', 'new hours' ); }
} );
add_action( 'template_redirect', static function () { header( 'Vary: Accept-Encoding' ); } );
add_filter( 'template_include', static function () { return __DIR__ . '/template.php'; }, PHP_INT_MAX );
require getenv( 'ORCHARD_WP' ) . '/wp-blog-header.php';
"""
# Exercise the enqueue action and print only the tested assets in the minimal fixture.
media_head = ("<?php do_action('wp_enqueue_scripts'); "
             "wp_print_styles(array('orchard-page-cache-media')); "
             "wp_print_scripts(array('orchard-page-cache-media', 'orchard-page-cache-viewport')); ?>")
template = '<html><head>' + media_head + '<title>Fixture</title></head><body><img src="/apple.png"></html>'


def response(script, case, uri="/", extra=None):
    env = dict(os.environ, REDIRECT_STATUS="200", REQUEST_METHOD="GET", REQUEST_URI=uri, QUERY_STRING=uri.partition("?")[2],
               SCRIPT_NAME="/index.php", SCRIPT_FILENAME=str(script), DOCUMENT_ROOT=str(site),
               HTTP_HOST="orchard.invalid", SERVER_NAME="orchard.invalid", SERVER_PORT="443",
               HTTPS="on", HTTP_ACCEPT="text/html", HTTP_USER_AGENT=ua, SERVER_PROTOCOL="HTTP/1.1",
               ORCHARD_WP=str(site), ORCHARD_CASE=case)
    env.update(extra or {})
    result = subprocess.run(["php-cgi"], env=env, stdout=subprocess.PIPE, check=True)
    headers, body = result.stdout.split(b"\r\n\r\n", 1)
    return BytesParser().parsebytes(headers), body


def wp(code):
    return subprocess.check_output(['php', '-r', "require getenv('ORCHARD_WP') . '/wp-load.php'; " + code],
                                   env=dict(os.environ, ORCHARD_WP=str(site)), text=True).strip()


def check_fast_bootstrap(script):
    # Use real options. A shutdown marker records whether the drop-in, the database stage or the MU fallback answered.
    fast = """<?php
define('WP_CACHE', true);
define('WP_USE_THEMES', true);
define('ORCHARD_PAGE_CACHE_FAST_BOOTSTRAP', true);
define('ORCHARD_CF_ZONE_ID', str_repeat('0', 32));
define('ORCHARD_CF_API_TOKEN', 'offline-fixture');
require_once getenv('ORCHARD_WP') . '/wp-includes/plugin.php';
register_shutdown_function(static function () {
    file_put_contents(getenv('ORCHARD_STAGE') ?: __DIR__.'/stage', ! class_exists('wpdb', false) ? 'drop-in' : (function_exists('wp_cache_init') ? 'normal' : 'fast'));
});
require getenv('ORCHARD_WP') . '/wp-blog-header.php';
"""
    marker = script.parent / 'stage'
    # Callbacks registered before the drop-in disable its reader, so the fixture renders through an ordinary plugin.
    fixture = site / 'wp-content/plugins/orchard-fixture.php'
    fixture.write_text("""<?php
/* Plugin Name: Orchard test fixture */
add_filter('pre_http_request', static function () { return new WP_Error('offline'); });
add_filter('template_include', static function () { return dirname($_SERVER['SCRIPT_FILENAME']).'/template.php'; }, PHP_INT_MAX);
""")

    def probe(stage, state, extra=None, hook='', uri='/', status=None):
        script.write_text(fast.replace("register_shutdown_function(", hook + "register_shutdown_function("))
        marker.unlink(missing_ok=True)
        headers, body = response(script, 'normal', uri, extra=extra)
        assert headers['X-Orchard-Cache'] == state and marker.read_text() == stage, (uri, headers.items(), marker.read_text(), body[:300])
        if status:
            assert (headers['Status'] or '').startswith(status), headers.items()
        return headers, body

    offline = "add_filter('pre_http_request', static function () { return new WP_Error('offline'); });"
    saved = wp("echo base64_encode(wp_json_encode(array_map('get_option', ['orchard_page_cache_settings','orchard_pc_remote_rules','orchard_pc_rules_status','active_plugins','permalink_structure'])));")
    ack = """update_option('orchard_page_cache_edge_done',get_option('orchard_page_cache_edge_wanted',''),false);
global $wpdb; $wpdb->delete($wpdb->prefix.'orchard_pc_index',['option_name'=>orchard_page_cache_job_name('purge',home_url('/'))]);"""
    alias = "Orchard_Page_Store::directory(false).'/'.orchard_page_cache_fast_key(home_url(%s)).'.json'"
    page = None
    try:
        wp(offline + """
$p=get_option('active_plugins'); $p[]='orchard-fixture.php'; update_option('active_plugins',$p);
$s=orchard_page_cache_settings();
$s=array_replace($s,['early'=>1,'early_paths'=>'/','edge'=>1,'manage_rules'=>1,'all_public_routes'=>1,
    'preload'=>0,'recent_warm'=>0,'edge_ttl'=>120,'ttl'=>3600,'exclusions'=>'']);
update_option('orchard_page_cache_settings',$s);
update_option('orchard_pc_remote_rules',1);
update_option('orchard_pc_rules_status','Synchronized.');
orchard_page_cache_content_changed();
""" + ack)
        _, original = probe('normal', 'MISS')
        headers, replay = probe('drop-in', 'EARLY-HIT')
        assert original == replay and b'/apple.png' in replay and headers['Cloudflare-CDN-Cache-Control'] == 'public, max-age=120'
        assert headers['Cache-Control'].startswith('private,') and headers['Set-Cookie'] is None
        for extra in ({'HTTP_COOKIE': 'session=1'}, {'HTTP_AUTHORIZATION': 'Bearer token'}, {'HTTP_DNT': '1'},
                      {'HTTP_X_FORWARDED_PROTO': 'http'}, {'HTTP_RANGE': 'bytes=0-10'}):
            assert probe('normal', 'BYPASS', extra)[0]['Cloudflare-CDN-Cache-Control'] == 'no-store'
        # A host that only differs in case, another language or an unlisted header cannot use the URL-scoped copy.
        probe('normal', 'EARLY-HIT', {'HTTP_HOST': 'Orchard.invalid'})
        probe('normal', 'HIT', {'HTTP_ACCEPT_LANGUAGE': 'fr'})
        probe('normal', 'BYPASS', {'HTTP_X_ORIGINAL_URL': '/other/'})
        probe('fast', 'EARLY-HIT', hook="define('MYSQL_CLIENT_FLAGS', MYSQLI_CLIENT_FOUND_ROWS);")
        probe('fast', 'EARLY-HIT', hook="add_action('init', '__return_true');")
        # An inactive sibling does not prevent a verified hit from the active copy.
        copy = site / 'wp-content/plugins/orchard-page-cache-copy'
        copy.mkdir()
        (copy / 'orchard-page-cache.php').write_text("<?php")
        try:
            probe('drop-in', 'EARLY-HIT')
        finally:
            (copy / 'orchard-page-cache.php').unlink()
            copy.rmdir()
        # A rejection from the database-stage reader must survive stale options in the late reader.
        with tempfile.TemporaryDirectory(dir=script.parent) as tmp:
            plugins = Path(tmp)
            plugin = plugins / 'orchard-page-cache'
            shutil.copytree(site / 'wp-content/plugins/orchard-page-cache', plugin)
            (plugins / fixture.name).symlink_to(fixture)
            reader = plugin / 'bootstrap-reader.php'
            source = reader.read_text()
            snapshot = "$orchard_page_cache_snapshot = $options;"
            assert source.count(snapshot) == 1
            reader.write_text(source.replace(snapshot, """
                add_filter('pre_option_orchard_pc_rules_status', static function () { return 'Stale'; });
                return;
                """ + snapshot))
            hook = f"define('WP_PLUGIN_DIR', '{plugins}'); define('MYSQL_CLIENT_FLAGS', MYSQLI_CLIENT_FOUND_ROWS);"
            assert probe('normal', 'BYPASS', hook=hook)[0]['Cloudflare-CDN-Cache-Control'] == 'no-store'
        # A newer drop-in next to an older plugin folder without the reader keeps the database stage.
        reader = site / 'wp-content/plugins/orchard-page-cache/fast-reader.php'
        reader.rename(reader.with_suffix('.off'))
        try:
            probe('fast', 'EARLY-HIT')
        finally:
            reader.with_suffix('.off').rename(reader)
        shared = reader.with_name('verified-early.php')
        shared.rename(shared.with_suffix('.off'))
        try:
            probe('normal', 'HIT')
        finally:
            shared.with_suffix('.off').rename(shared)
        db = site / 'wp-content/db.php'
        with db.open('x') as stream:
            stream.write("<?php")
        try:
            probe('fast', 'EARLY-HIT')
        finally:
            db.unlink()
        other = site / 'wp-content/object-cache.php'
        # Only touch a file we exclusively created in the disposable installation.
        with other.open('x') as stream:
            stream.write("<?php define('DONOTCACHEPAGE', true);")
        try:
            probe('normal', 'BYPASS')
        finally:
            other.unlink()
        # A stock loader can delegate to a modified runtime that restricts access.
        loader = Path(__file__).resolve().parents[2] / 'orchard-object-cache/src/orchard-object-cache/drop-in.php'
        with tempfile.TemporaryDirectory(dir=script.parent) as fixture_dir:
            plugins = Path(fixture_dir)
            (plugins / 'orchard-page-cache').symlink_to(site / 'wp-content/plugins/orchard-page-cache', target_is_directory=True)
            (plugins / 'orchard-fixture.php').symlink_to(fixture)
            local = plugins / 'orchard-object-cache'
            local.mkdir()
            api = local / 'api.php'
            api.write_text("<?php define('DONOTCACHEPAGE', true);")
            with other.open('xb') as stream:
                stream.write(loader.read_bytes())
            try:
                hook = f"define('WP_PLUGIN_DIR', '{plugins}');"
                probe('normal', 'BYPASS', hook=hook)
                # Identical API bytes loaded through a file symlink can require a different sibling.
                for filename in ('api.php', 'bootstrap.php', 'storage.php', 'connection.php', 'cache.php'):
                    (local / filename).write_bytes((loader.parent / filename).read_bytes())
                (plugins / 'bootstrap.php').write_text("<?php define('DONOTCACHEPAGE', true); require __DIR__.'/orchard-object-cache/bootstrap.php';")
                api.rename(plugins / 'api.php')
                api.symlink_to(plugins / 'api.php')
                probe('normal', 'BYPASS', hook=hook)
            finally:
                other.unlink()
        # Register after wp_debug_mode(), which itself calls wp_doing_ajax() very early.
        for name in ('wp_doing_cron', 'wp_doing_ajax', 'query', 'log_query_custom_data'):
            hook = """add_filter('enable_loading_advanced_cache_dropin', static function ($enabled) {
                add_filter('%s', static function ($value) { wp_cache_get('orchard_test_override'); return $value; });
                return $enabled;
            });""" % name
            assert probe('normal', 'EARLY-HIT', hook=hook)[1] == original
        probe('normal', 'EARLY-HIT', hook="add_action('shutdown', static function () { file_put_contents(__DIR__.'/shutdown', 'ran'); });")
        assert (script.parent / 'shutdown').read_text() == 'ran'
        mu = script.parent / 'mu'
        mu.mkdir()
        (mu / 'private.php').write_text("<?php define('DONOTCACHEPAGE', true);")
        probe('normal', 'BYPASS', hook="define('WPMU_PLUGIN_DIR', __DIR__.'/mu');")
        probe('normal', 'EARLY-HIT', hook="add_filter('enable_loading_object_cache_dropin', '__return_false');")
        probe('normal', 'EARLY-HIT', hook="add_action('muplugins_loaded', static function () {});")
        probe('normal', 'BYPASS', hook="add_action('muplugins_loaded', static function () { define('DONOTCACHEPAGE',true); });")
        probe('normal', 'HIT', hook="add_filter('pre_option_orchard_pc_rules_status', static function () {return 'Failed';});")
        # Database markers written without WordPress hooks still reach the drop-in reader.
        rules = "global $wpdb; $wpdb->update($wpdb->options,['option_value'=>'%s'],['option_name'=>'orchard_pc_rules_status']);"
        wp(rules % 'Failed')
        probe('normal', 'HIT')
        wp(rules % 'Synchronized.')
        probe('drop-in', 'EARLY-HIT')
        wp(offline + "orchard_page_cache_index_set(orchard_page_cache_job_name('purge',home_url('/')), '1');")
        assert probe('normal', 'HIT')[0]['Cloudflare-CDN-Cache-Control'] == 'no-store'
        wp(offline + ack)
        probe('drop-in', 'EARLY-HIT')
        wp(offline + "orchard_page_cache_index_set(orchard_page_cache_locale_name(['epoch'=>get_option('orchard_page_cache_epoch'),'url'=>home_url('/')]), '1');")
        assert probe('normal', 'HIT')[0]['Cloudflare-CDN-Cache-Control'] == 'no-store'
        wp("global $wpdb; $wpdb->delete($wpdb->prefix.'orchard_pc_index',['option_name'=>orchard_page_cache_locale_name(['epoch'=>get_option('orchard_page_cache_epoch'),'url'=>home_url('/')])]);")
        probe('drop-in', 'EARLY-HIT')
        wp(offline + "update_option('orchard_page_cache_edge_wanted',wp_generate_uuid4());")
        assert probe('normal', 'HIT')[0]['Cloudflare-CDN-Cache-Control'] == 'no-store'
        wp(offline + ack)
        probe('drop-in', 'EARLY-HIT')
        # A revision changed directly in the index table is authoritative even though the URL-scoped copy still names the old one.
        wp("orchard_page_cache_index_set(orchard_page_cache_revision_name(get_option('orchard_page_cache_epoch'), home_url('/')), wp_generate_uuid4());")
        probe('normal', 'MISS')
        probe('drop-in', 'EARLY-HIT')
        wp(offline + "orchard_page_cache_invalidate_urls([home_url('/')]);" + ack)
        probe('normal', 'MISS')
        probe('drop-in', 'EARLY-HIT')
        wp(offline + "orchard_page_cache_content_changed();" + ack)
        probe('normal', 'MISS')
        probe('drop-in', 'EARLY-HIT')
        # A plugin deactivated by editing the option directly leaves the drop-in in place but must stop every early read.
        wp("global $wpdb; $p=array_values(array_diff(get_option('active_plugins'),['orchard-page-cache/orchard-page-cache.php']));"
           "$wpdb->update($wpdb->options,['option_value'=>serialize($p)],['option_name'=>'active_plugins']); wp_cache_flush();")
        headers, _ = probe('normal', None)
        assert headers['X-Orchard-Cache'] is None, headers.items()
        wp("global $wpdb; $p=get_option('active_plugins'); $p[]='orchard-page-cache/orchard-page-cache.php';"
           "$wpdb->update($wpdb->options,['option_value'=>serialize($p)],['option_name'=>'active_plugins']); wp_cache_flush();")
        probe('drop-in', 'EARLY-HIT')
        # A copy past its lifetime is never served. Repair keeps the original render time, so the lifetime cannot grow.
        stale = wp("$f=" + alias % "'/'" + "; $m=json_decode(file_get_contents($f),true); $m['at']-=4000; file_put_contents($f,wp_json_encode($m)); echo $m['at'];")
        probe('fast', 'EARLY-HIT')
        assert wp("echo json_decode(file_get_contents(" + alias % "'/'" + "),true)['at'];") == str(int(stale) + 4000)
        probe('drop-in', 'EARLY-HIT')
        # An older render that wins the publish race leaves a stale URL-scoped copy. The database stage repairs it.
        older = wp("echo base64_encode(file_get_contents(" + alias % "'/'" + "));")
        wp(offline + "orchard_page_cache_invalidate_urls([home_url('/')]);" + ack)
        probe('normal', 'MISS')
        wp("file_put_contents(" + alias % "'/'" + ", base64_decode('" + older + "'));")
        probe('fast', 'EARLY-HIT')
        probe('drop-in', 'EARLY-HIT')
        # A corrupted body is rejected by every reader and rendered again.
        wp("$m=json_decode(file_get_contents(" + alias % "'/'" + "),true); file_put_contents(Orchard_Page_Store::directory(false).'/'.$m['hash'].'.html', ' ', FILE_APPEND);")
        probe('normal', 'MISS')
        probe('drop-in', 'EARLY-HIT')
        # A failed write never leaves an earlier revision reachable.
        leaf = Path(wp("echo Orchard_Page_Store::directory(false);"))
        wp(offline + "orchard_page_cache_invalidate_urls([home_url('/')]);" + ack)
        if os.geteuid() != 0:
            leaf.chmod(0o500)
            try:
                probe('normal', 'BYPASS')
                probe('normal', 'BYPASS')
            finally:
                leaf.chmod(0o700)
        probe('normal', 'MISS')
        probe('drop-in', 'EARLY-HIT')
        wp(offline + "$s=orchard_page_cache_settings();$s['edge']=0;update_option('orchard_page_cache_settings',$s);")
        probe('normal', 'MISS')
        assert probe('drop-in', 'EARLY-HIT')[0]['Cloudflare-CDN-Cache-Control'] == 'no-store'
        # Singular visibility changed directly in the database, without hooks or a new revision.
        wp("update_option('permalink_structure', '/%postname%/'); flush_rewrite_rules(false);")
        page = wp(offline + """$id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Fast fixture','post_name'=>'fast-fixture']);
$s=orchard_page_cache_settings();$s['early_paths']="/\\n/fast-fixture/";update_option('orchard_page_cache_settings',$s); echo $id;""")
        uri = '/fast-fixture/'
        probe('normal', 'MISS', uri=uri)
        probe('drop-in', 'EARLY-HIT', uri=uri)
        # Hold a verified read open while another connection invalidates its URL.
        with tempfile.TemporaryDirectory(dir=script.parent) as tmp:
            plugins = Path(tmp)
            plugin = plugins / 'orchard-page-cache'
            shutil.copytree(site / 'wp-content/plugins/orchard-page-cache', plugin)
            (plugins / fixture.name).symlink_to(fixture)
            store = plugin / 'disk-store.php'
            source = store.read_text()
            body_read = "return array( $body, $meta['type'], $meta['at']"
            assert source.count(body_read) == 1
            store.write_text(source.replace(body_read, """
                if ( ! class_exists('wpdb', false) ) {
                    touch(__DIR__.'/body-read');
                    $deadline = microtime(true) + 10;
                    while (!file_exists(__DIR__.'/resume') && microtime(true) < $deadline) { usleep(1000); }
                }
                """ + body_read))
            with ThreadPoolExecutor(max_workers=1) as worker:
                pending = worker.submit(probe, 'normal', 'MISS', hook=f"define('WP_PLUGIN_DIR', '{plugins}');", uri=uri)
                try:
                    deadline = time.monotonic() + 10
                    while not (plugin / 'body-read').exists() and time.monotonic() < deadline and not pending.done():
                        time.sleep(.01)
                    assert (plugin / 'body-read').exists()
                    wp(offline + f"orchard_page_cache_invalidate_urls([home_url('{uri}')]);")
                finally:
                    (plugin / 'resume').touch()
                pending.result()
        probe('drop-in', 'EARLY-HIT', uri=uri)
        for change in ("['post_status'=>'draft']", "['post_status'=>'PUBLISH']", "['post_password'=>'secret']", "['post_password'=>' ']"):
            wp(f"global $wpdb; $wpdb->update($wpdb->posts,{change},['ID'=>{page}]);")
            # WordPress may redirect or render a password form. Whatever it answers, no cache may replay the page.
            script.write_text(fast)
            marker.unlink(missing_ok=True)
            headers, _ = response(script, 'normal', uri)
            assert headers['X-Orchard-Cache'] in (None, 'BYPASS') and marker.read_text() == 'normal', (change, headers.items())
            assert 'no-store' in (headers['Cloudflare-CDN-Cache-Control'] or headers['Cache-Control'] or ''), (change, headers.items())
            wp(f"global $wpdb; $wpdb->update($wpdb->posts,['post_status'=>'publish','post_password'=>''],['ID'=>{page}]); clean_post_cache({page});")
            probe('drop-in', 'EARLY-HIT', uri=uri)
        check_fast_concurrency(script, probe, page, uri)
        # Cleaning the fixture's post cache invalidates the home page, so render it again first.
        probe('normal', 'MISS')
        probe('drop-in', 'EARLY-HIT')
        # Deny the final freshness query, which disables the drop-in and database stages and fails the must-use stage. The normal variant is still warm.
        deny = """add_filter('query', static function ($sql) {
            return strpos($sql, 'SELECT e.option_value AS epoch, r.option_value AS revision') === 0 ? $sql.' AND 1=0' : $sql;
        });"""
        assert probe('normal', 'BYPASS', hook=deny)[0]['Cloudflare-CDN-Cache-Control'] == 'no-store'
        probe('drop-in', 'EARLY-HIT')
    finally:
        if page:
            wp(f"wp_delete_post({page}, true);")
        wp(offline + "$saved=json_decode(base64_decode('" + saved + "'),true);"
           "foreach(['orchard_page_cache_settings','orchard_pc_remote_rules','orchard_pc_rules_status','active_plugins','permalink_structure'] as $k=>$name) {"
           "if(false===$saved[$k])delete_option($name);else update_option($name,$saved[$k]);} flush_rewrite_rules(false);")
        fixture.unlink()


def check_fast_concurrency(script, probe, page, uri):
    # Flip visibility directly in the database while requests run concurrently. Each state lasts longer than a request,
    # so a hit that starts and ends while the page is certainly private shows a visibility check was skipped.
    import threading
    import time
    log = script.parent / 'flips'
    stop = script.parent / 'stop-flips'
    for leftover in (log, stop):
        leftover.unlink(missing_ok=True)
    flipper = subprocess.Popen(['php', '-r', """require getenv('ORCHARD_WP') . '/wp-load.php'; global $wpdb; $public = true;
while (!file_exists(getenv('ORCHARD_STOP'))) {
    $public = !$public;
    usleep($public ? random_int(1500000, 2500000) : random_int(300000, 600000));
    $before = microtime(true);
    $wpdb->update($wpdb->posts, ['post_status' => $public ? 'publish' : 'private'], ['ID' => (int) getenv('ORCHARD_PAGE')]);
    file_put_contents(getenv('ORCHARD_LOG'), sprintf("%.6f %.6f %d\\n", $before, microtime(true), $public), FILE_APPEND);
}
$wpdb->update($wpdb->posts, ['post_status' => 'publish'], ['ID' => (int) getenv('ORCHARD_PAGE')]);"""],
                               env=dict(os.environ, ORCHARD_WP=str(site), ORCHARD_STOP=str(stop), ORCHARD_LOG=str(log), ORCHARD_PAGE=page))
    results = []
    deadline = time.time() + 30
    errors = []

    def worker(number):
        marker = script.parent / f'stage-{number}'
        try:
            work(marker)
        except Exception as error:
            errors.append(error)
        marker.unlink(missing_ok=True)

    def work(marker):
        while time.time() < deadline:
            marker.unlink(missing_ok=True)
            start = time.time()
            headers, _ = response(script, 'normal', uri, extra={'ORCHARD_STAGE': str(marker)})
            end = time.time()
            results.append((start, end, headers['X-Orchard-Cache'], marker.read_text() if marker.exists() else ''))

    try:
        threads = [threading.Thread(target=worker, args=(number,)) for number in range(4)]
        for thread in threads:
            thread.start()
        for thread in threads:
            thread.join()
    finally:
        stop.touch()
        flipper.wait(timeout=30)
        flips = [(float(before), float(after), state == '1') for before, after, state in
                 (line.split() for line in log.read_text().splitlines())] if log.exists() else []
        log.unlink(missing_ok=True)
        stop.unlink(missing_ok=True)
    assert not errors and len(flips) >= 10, (errors, len(flips))
    # The page is certainly private from the end of a private update until the start of the next public one.
    private = [(flips[i][1], flips[i + 1][0]) for i in range(len(flips) - 1) if not flips[i][2]]
    inside = [r for r in results if any(low <= r[0] and r[1] <= high for low, high in private)]
    leaked = [r for r in inside if r[2] in ('EARLY-HIT', 'HIT')]
    fast = [r for r in results if r[2] == 'EARLY-HIT' and r[3] == 'drop-in']
    assert not leaked and len(inside) >= 10 and len(fast) >= 10, (leaked, len(inside), len(fast), len(results))
    wp(f"clean_post_cache({page});")
    probe('drop-in', 'EARLY-HIT', uri=uri)

def check_managed_edge(script):
    # Use the installed drop-in and real database markers. All HTTP calls are blocked by the fixture.
    setup = """
define( 'ORCHARD_CF_ZONE_ID', str_repeat( '0', 32 ) );
define( 'ORCHARD_CF_API_TOKEN', 'offline-fixture' );
add_filter( 'pre_option_orchard_pc_remote_rules', '__return_true' );
add_filter( 'pre_option_orchard_pc_rules_status', static function () { return 'Synchronized.'; } );
"""
    managed = (bootstrap.replace("define( 'ORCHARD_CACHE_DIR', __DIR__ );", "")
               .replace("add_filter( 'pre_option_home'", setup + "add_filter( 'pre_option_home'")
               .replace("'edge' => 0", "'edge' => 1, 'manage_rules' => 1, 'all_public_routes' => 1, 'edge_ttl' => 90"))
    script.write_text(managed)
    # The previous origin-only entry cannot become a shared early response when the rule expands.
    assert response(script, 'normal')[0]['X-Orchard-Cache'] == 'HIT'
    # Earlier offline tests can leave a full purge and a homepage job unacknowledged.
    acknowledge = """
update_option('orchard_page_cache_edge_done', get_option('orchard_page_cache_edge_wanted', ''), false);
global $wpdb;
$wpdb->delete($wpdb->prefix.'orchard_pc_index', ['option_name'=>orchard_page_cache_job_name('purge', 'https://orchard.invalid/')]);
"""
    wp("orchard_page_cache_content_changed();" + acknowledge)
    # Simulate a visibility change before the URL revision or the object cache has caught up.
    wp("""
global $wpdb;
$id = wp_insert_post(['post_type'=>'page', 'post_status'=>'publish', 'post_title'=>'Visibility fixture']);
$ctx = ['url'=>'https://orchard.invalid/visibility-test/', 'epoch'=>get_option('orchard_page_cache_epoch'), 'rev'=>'', 'post_id'=>$id];
if (!$id || !orchard_page_cache_context_current($ctx, true)) { throw new Exception('Public post missing'); }
get_post($id);
foreach ([['post_password'=>'secret'], ['post_password'=>' '], ['post_password'=>'', 'post_status'=>'PUBLISH'], ['post_status'=>'draft']] as $change) {
    $wpdb->update($wpdb->posts, $change, ['ID'=>$id]);
    if (orchard_page_cache_context_current($ctx, true)) { throw new Exception('Private post eligible'); }
}
wp_delete_post($id, true);
""" + acknowledge)
    cold, rendered = response(script, 'normal')
    assert cold['X-Orchard-Cache'] == 'MISS' and b'/apple.png' in rendered, cold.items()

    def check(state, policy, uri='/', **extra):
        headers, body = response(script, 'normal', uri, extra=extra)
        assert headers['X-Orchard-Cache'] == state, (state, headers.items())
        assert headers['Cloudflare-CDN-Cache-Control'] == policy, headers.items()
        if state == 'EARLY-HIT':
            assert body == rendered and headers['Cache-Control'].startswith('private,')

    public = 'public, max-age=90'
    check('EARLY-HIT', public, HTTP_CF_VISITOR='{"scheme":"https"}', HTTP_CF_RAY='fixture')
    check('HIT', 'no-store', '/?utm_source=fixture')
    for extra in ({'HTTP_AUTHORIZATION': 'Bearer fixture'}, {'HTTP_COOKIE': 'session=1'},
                  {'HTTP_DNT': '1'}, {'HTTP_X_FORWARDED_PROTO': 'http'}):
        check('BYPASS', 'no-store', **extra)

    # A disk entry stays on hand through policy changes and outstanding purge requests.
    script.write_text(managed.replace("'all_public_routes' => 1", "'all_public_routes' => 0, 'edge_paths' => '/'"))
    check('EARLY-HIT', public)
    script.write_text(managed.replace("'all_public_routes' => 1", "'all_public_routes' => 0, 'edge_paths' => '/other/'"))
    check('EARLY-HIT', 'no-store')
    script.write_text(managed.replace("'offline-fixture'", "''"))
    check('HIT', 'no-store')
    script.write_text(managed.replace("'Synchronized.'", "'Sync failed'"))
    assert response(script, 'normal')[0]['X-Orchard-Cache'] == 'HIT'
    script.write_text(managed.replace(setup, setup + "add_filter('orchard_page_cache_negotiated_locale', '__return_true');"))
    check('HIT', 'no-store')
    cookie = "add_filter('pre_determine_locale', static function ($locale) { header('Set-Cookie: test=1'); return $locale; });"
    script.write_text(managed.replace(setup, setup + cookie))
    check('BYPASS', 'no-store')
    script.write_text(managed.replace("'ttl' => 0", "'ttl' => 45"))
    limited, _ = response(script, 'normal')
    assert limited['X-Orchard-Cache'] == 'EARLY-HIT'
    assert 0 < int(limited['Cloudflare-CDN-Cache-Control'].split('max-age=')[1]) <= 45
    script.write_text(managed)
    wp("update_option('orchard_page_cache_edge_wanted', wp_generate_uuid4(), false);")
    check('HIT', 'no-store')
    wp("update_option('orchard_page_cache_edge_done', get_option('orchard_page_cache_edge_wanted'), false);")
    check('EARLY-HIT', public)
    for marker in ("orchard_page_cache_job_name('purge', 'https://orchard.invalid/')",
                   "orchard_page_cache_locale_name(['epoch'=>get_option('orchard_page_cache_epoch'), 'url'=>'https://orchard.invalid/'])"):
        wp(f"orchard_page_cache_index_set({marker}, '1');")
        try:
            check('HIT', 'no-store')
        finally:
            wp(f"global $wpdb; $wpdb->delete($wpdb->prefix.'orchard_pc_index', ['option_name'=>{marker}]);")
        check('EARLY-HIT', public)

    wp("orchard_page_cache_invalidate_urls(array('https://orchard.invalid/'));" + acknowledge)
    check('MISS', public)
    check('EARLY-HIT', public)


with tempfile.TemporaryDirectory() as work:
    script = Path(work, "index.php")
    script.write_text(bootstrap)
    Path(work, "template.php").write_text(template)
    for uri in ('/?rest_route=/wp/v2/types', '/?feed=rss2', '/?sitemap=index', '/?robots=1'):
        baseline, _ = response(script, 'baseline', uri)
        actual, _ = response(script, 'normal', uri)
        for header in ('Status', 'Cache-Control', 'Cloudflare-CDN-Cache-Control', 'X-Orchard-Cache'):
            assert baseline[header] == actual[header], (uri, header, baseline[header], actual[header])
    fixtures = [
        ('<input name="auth" value="abcde12345">', 'BYPASS'),
        ('<script>const t = "1234567890";</script>', 'BYPASS'),
        ('<script type="application/ld+json">{"telephone":"4165551234","ts":1733312345}</script><p data-timestamp="1733312345">Published</p>', 'MISS'),
        ('<?php echo wp_create_nonce("fixture"); ?>', 'BYPASS'),
        ('<p>Call 4165551234</p><a href="tel:4165551234">Call</a>', 'MISS'),
        ('<script type="application/ld+json">{"faxNumber":"4165551235","phone":"4165551236","time":1733312345,"created":1733312346}</script>'
         '<p data-time="1733312345" data-phone="4165551234">Published</p>', 'MISS'),
        ('<?php echo get_transient("orchard_fragment"); ?>', 'BYPASS'),
    ]
    wp("set_transient('orchard_fragment', '<form><input type=\"hidden\" name=\"check\" value=\"4821937465\"></form>', 600);")
    for snippet, state in fixtures:
        wp("orchard_page_cache_content_changed();")
        Path(work, 'template.php').write_text(template.replace('<img', snippet + '<img'))
        headers, body = response(script, 'normal')
        assert headers['X-Orchard-Cache'] == state, (snippet, headers)
        if state == 'BYPASS':
            assert headers['X-Orchard-Bypass'] == 'token', (snippet, headers)
    # Register at template render time, after Orchard has registered its enhancement filter.
    late_footer = '''<?php
    add_filter('wp_template_enhancement_output_buffer', static function ($html) {
        return str_replace('</html>', '<footer>Theme footer</footer></html>', $html);
    }, PHP_INT_MAX);
    ?>'''
    Path(work, 'template.php').write_text(late_footer + template)
    wp("orchard_page_cache_content_changed();")
    for case, state in (('normal', 'MISS'), ('normal', 'HIT'), ('early', 'EARLY-HIT')):
        headers, body = response(script, case)
        assert headers['X-Orchard-Cache'] == state, (state, headers.items(), body[:500])
        assert body.count(b'<footer>Theme footer</footer>') == 1, state
        if state == 'MISS':
            rendered_body = body
        else:
            assert body == rendered_body, state

    late_token = late_footer.replace('Theme footer', '<input name="_wpnonce" value="fixture">')
    late_private_header = """<?php
    add_action('wp_finalized_template_enhancement_output_buffer', static function () {
        header('Cache-Control: private, no-store');
    }, PHP_INT_MAX);
    ?>"""
    for callback in (late_token, late_private_header):
        wp("orchard_page_cache_content_changed();")
        Path(work, 'template.php').write_text(callback + template)
        for case in ('normal', 'normal', 'early'):
            headers, body = response(script, case)
            assert headers['X-Orchard-Cache'] == 'BYPASS', (case, headers.items())
            assert headers['Cache-Control'] == 'private, no-store'
            if callback == late_token:
                assert headers['X-Orchard-Bypass'] == 'token' and b'name="_wpnonce"' in body

    Path(work, 'index.php').write_text(bootstrap.replace('Vary: Accept-Encoding', 'Vary: Accept-encoding'))
    Path(work, 'template.php').write_text(template.replace(
        '<img', '<?php for ($i = 0; $i < 600; ++$i) { get_post_meta(1, "fixture_field_$i", true); } ?><img'))
    headers, body = response(script, 'normal')
    assert headers['X-Orchard-Cache'] == 'MISS', headers
    wp("orchard_page_cache_content_changed();")
    Path(work, 'template.php').write_text(template.replace('<img', (
        '<?php $id = (int)get_option("page_on_front") ?: 1; '
        'echo esc_html(get_post_meta($id, "late_fixture", true)); '
        'update_post_meta($id, "late_fixture", wp_generate_uuid4()); ?><img')))
    headers, _ = response(script, 'normal')
    assert headers['X-Orchard-Cache'] == 'BYPASS', 'A metadata write during rendering escaped the batched check'
    fixture = wp('echo wp_insert_post(array("post_title" => "Meta fixture", "post_status" => "publish"));')
    other = wp('echo wp_insert_post(array("post_title" => "Other meta fixture", "post_status" => "publish"));')
    wp(f'for ($i = 0; $i <= 10; ++$i) {{ update_post_meta({fixture}, "fixture_field_$i", "value-old"); }}')
    Path(work, 'index.php').write_text(bootstrap.replace('Vary: Accept-Encoding', 'Vary: ACCEPT-encoding'))
    Path(work, 'template.php').write_text(template.replace('<img', (
        f'<?php for ($i = 0; $i < 10; ++$i) {{ get_post_meta({fixture}, "fixture_field_$i", true); }} '
        f'echo "<p>" . esc_html(get_post_meta({fixture}, "fixture_field_10", true)) . "</p>"; ?><img')))
    headers, body = response(script, 'normal')
    assert headers['X-Orchard-Cache'] == 'MISS' and b'<p>value-old</p>' in body, (headers, body[:300])
    headers, body = response(script, 'normal')
    assert headers['X-Orchard-Cache'] == 'HIT' and b'<p>value-old</p>' in body, (headers, body[:300])
    wp(f'update_post_meta({other}, "fixture_field_10", "unrelated");')
    headers, body = response(script, 'normal')
    assert headers['X-Orchard-Cache'] == 'HIT', ('An unrelated post refreshed the page', headers)
    wp(f'update_post_meta({fixture}, "fixture_field_10", "value-new");')
    headers, body = response(script, 'normal')
    assert headers['X-Orchard-Cache'] == 'MISS' and b'<p>value-new</p>' in body, (headers, body[:300])
    Path(work, 'index.php').write_text(bootstrap.replace('Vary: Accept-Encoding', 'Vary: ACCEPT-ENCODING'))
    Path(work, 'template.php').write_text(template.replace(
        '<img', '<?php for ($i = 1; $i <= 600; ++$i) { get_post_meta(100000 + $i, "fixture_field", true); } ?><img'))
    headers, body = response(script, 'normal')
    assert headers['X-Orchard-Cache'] == 'BYPASS' and headers['X-Orchard-Bypass'] == 'dependencies', headers
    # A different variant keeps the following normal cold/hit test independent.
    Path(work, 'index.php').write_text(bootstrap.replace('Vary: Accept-Encoding', 'Vary: accept-encoding'))
    Path(work, 'template.php').write_text(template)
    consent = '<?php if (isset($_SERVER["HTTP_DNT"]) || isset($_SERVER["HTTP_SEC_GPC"])) { echo "<p>privacy requested</p>"; } ?>'
    Path(work, 'template.php').write_text(template.replace('<img', consent + '<img'))
    def check_privacy(case, signal):
        headers, body = response(script, case, extra={signal: "1"})
        assert headers["X-Orchard-Cache"] == "BYPASS" and b"<p>privacy requested</p>" in body, (case, signal, headers)
        assert headers["Cache-Control"] == "private, no-store" and headers["Cloudflare-CDN-Cache-Control"] == "no-store"
    for signal in ("HTTP_DNT", "HTTP_SEC_GPC"):
        check_privacy("normal", signal)
    for case, state in (("normal", "MISS"), ("normal", "HIT"), ("early", "EARLY-HIT")):
        headers, body = response(script, case)
        assert headers["X-Orchard-Cache"] == state, (case, headers, body[:180])
        vary = {v.strip().lower() for h in headers.get_all("Vary", []) for v in h.split(",")}
        assert {"accept-encoding", "cookie", "authorization", "dnt", "sec-gpc"} <= vary, vary
        assert headers["Cache-Control"] == "private, max-age=60"
        assert b'data-orchard-src="/apple.png"' in body and b"<p>privacy requested</p>" not in body
        assert body.count(b"video.js") == 1 and body.index(b"video.js") < body.index(b"</html>")
    proxy = {"HTTP_X_FORWARDED_FOR": "203.0.113.7", "HTTP_X_FORWARDED_PROTO": "https", "HTTP_X_FORWARDED_PORT": "443", "HTTP_X_REAL_IP": "203.0.113.7",
             "HTTP_CF_CONNECTING_IP": "203.0.113.7", "HTTP_CF_RAY": "8f0000000000abcd-YYZ", "HTTP_VIA": "1.1 proxy",
             "HTTP_CF_VISITOR": '{"scheme":"https"}'}
    wp("orchard_page_cache_content_changed();")
    for expected in ("MISS", "HIT"):
        headers, _ = response(script, "normal", extra=proxy)
        assert headers["X-Orchard-Cache"] == expected, (expected, headers.items())
    headers, _ = response(script, "early", extra=proxy)
    assert headers["X-Orchard-Cache"] == "EARLY-HIT", headers
    # Apache may export an empty authorization variable even on anonymous GETs.
    for value, expected in (("", "EARLY-HIT"), ("0", "BYPASS"), ("Bearer fixture", "BYPASS")):
        headers, _ = response(script, "early", extra={"HTTP_AUTHORIZATION": value})
        assert headers["X-Orchard-Cache"] == expected, (value, headers.items())
    for forwarded in ({"HTTP_X_FORWARDED_PROTO": "http"}, {"HTTP_X_FORWARDED_PROTO": "https, http"},
                      {"HTTP_CF_VISITOR": '{"scheme":"http"}'}, {"HTTP_CF_VISITOR": "https"},
                      {"HTTP_X_FORWARDED_PORT": "8443"}, {"HTTP_X_FORWARDED_PORT": "443, 8443"}):
        headers, _ = response(script, "early", extra=forwarded)
        assert headers["X-Orchard-Cache"] != "EARLY-HIT", (forwarded, headers)
    diagnostics = bootstrap.replace("header( 'Vary: Accept-Encoding' );", "header( 'Vary: accept-encoding' ); header('X-Request-Id: ' . uniqid()); header('Server-Timing: app;dur=' . hrtime(true));")
    Path(work, 'index.php').write_text(diagnostics)
    first, _ = response(script, 'normal')
    second, _ = response(script, 'normal')
    assert second['X-Orchard-Cache'] == 'HIT' and second['X-Request-Id'] != first['X-Request-Id']
    Path(work, 'index.php').write_text(bootstrap.replace('Vary: Accept-Encoding', 'Vary: accept-encoding'))
    for case, expected in (('normal', 'HIT'), ('early', 'EARLY-HIT')):
        headers, _ = response(script, case, extra={'HTTP_CACHE_CONTROL': 'max-age=0', 'HTTP_PRAGMA': 'no-cache'})
        assert headers['X-Orchard-Cache'] == expected
        headers, _ = response(script, case, extra={'HTTP_CACHE_CONTROL': 'no-store'})
        assert headers['X-Orchard-Cache'] == 'BYPASS'
    for signal in ("HTTP_DNT", "HTTP_SEC_GPC"):
        check_privacy("normal", signal)
        check_privacy("early", signal)
    headers, _ = response(script, "early", extra={"HTTP_X_FIXTURE_UNKNOWN": "1"})
    assert headers["X-Orchard-Cache"] == "HIT", headers
    headers, body = response(script, "status")
    assert headers["Status"].startswith("503") and body == b"Maintenance window", (headers, body[:180])
    Path(work, 'template.php').write_text('<html><head>' + media_head + '</head><body><img loading="lazy" src="/existing"><img src="/one"><img src="/two"><img src="/three"></body></html>')
    headers, body = response(script, 'profile')
    assert b'viewport.js' in body and body.count(b'data-orchard-viewport') == 4, (headers, body[:1000])
    class ProfileImages(HTMLParser):
        def handle_starttag(self, tag, attrs):
            if tag == 'img':
                image = dict(attrs)
                profile_images[image['src']] = image.get('loading')
    profile_images = {}
    ProfileImages().feed(body.decode())
    assert profile_images == {'/existing': 'lazy', '/one': None, '/two': None, '/three': 'lazy'}, profile_images
    Path(work, 'template.php').write_text(template.replace('<img', '<p>locale:<?php echo esc_html( determine_locale() ); ?></p><img'))
    wp('orchard_page_cache_invalidate_urls(array("https://orchard.invalid/"));')
    for index, language in enumerate(("de", "es", "it", "nl", "pt-BR", "sv")):
        vary = ''.join(c.upper() if i in (index, index + 8) else c for i, c in enumerate('accept-encoding'))
        Path(work, 'index.php').write_text(bootstrap.replace('Vary: Accept-Encoding', 'Vary: ' + vary))
        response(script, "early", extra={"HTTP_ACCEPT_LANGUAGE": language})
        headers, body = response(script, "early", extra={"HTTP_ACCEPT_LANGUAGE": language})
        expected_early = index < 4
        assert (headers["X-Orchard-Cache"] == "EARLY-HIT") == expected_early and b"<p>locale:en_US</p>" in body, (language, headers, body[:300])
    Path(work, 'index.php').write_text(bootstrap.replace('Vary: Accept-Encoding', 'Vary: accept-encoding'))
    for edit in range(8):
        wp('orchard_page_cache_invalidate_urls(array("https://orchard.invalid/"));')
        revised = {"HTTP_ACCEPT_LANGUAGE": f"x-edit-{edit}"}
        response(script, "early", extra=revised)
        headers, body = response(script, "early", extra=revised)
        assert headers["X-Orchard-Cache"] == "EARLY-HIT", ('A new revision could not reuse a language slot', edit, headers)
    language_rows = wp('global $wpdb; $slots = "orchard_pc_v2_" . get_option("orchard_page_cache_epoch") . "_lang_" . hash("sha256", "https://orchard.invalid/") . "_"; '
                       'echo $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}orchard_pc_index WHERE option_name LIKE %s", $wpdb->esc_like($slots) . "%"));')
    assert 1 <= int(language_rows) <= 4, ('Language slots grew with each revision', language_rows)
    wp('orchard_page_cache_invalidate_urls(array("https://orchard.invalid/"));')
    english = {"HTTP_ACCEPT_LANGUAGE": "en-US,en;q=0.9"}
    french = {"HTTP_ACCEPT_LANGUAGE": "fr-FR,fr;q=0.9"}
    response(script, "early", extra=english)
    headers, body = response(script, "early", extra=english)
    assert headers["X-Orchard-Cache"] == "EARLY-HIT" and b"<p>locale:en_US</p>" in body, (headers, body[:300])
    for _ in range(2):
        headers, body = response(script, "early", extra=french)
        assert headers["X-Orchard-Cache"] != "EARLY-HIT" and b"<p>locale:fr_FR</p>" in body, ('French visitor got another language', headers, body[:300])
    headers, body = response(script, "early", extra=english)
    assert b"<p>locale:en_US</p>" in body, (headers, body[:300])
    wp('orchard_page_cache_content_changed();')
    fixed_locale = bootstrap.replace("add_filter( 'pre_option_home'", "add_filter('orchard_page_cache_url_locale', static function () { return 'fr_FR'; });\nadd_filter( 'pre_option_home'")
    Path(work, 'index.php').write_text(fixed_locale)
    response(script, "early", extra=french)
    headers, body = response(script, "early", extra=french)
    assert headers['X-Orchard-Cache'] == 'EARLY-HIT' and b'<p>locale:fr_FR</p>' in body
    record = wp('echo wp_insert_post(array("post_type" => "orchard_internal", "post_title" => "Featured record", "post_status" => "publish"));')
    os.environ["ORCHARD_RECORD"] = record
    Path(work, 'index.php').write_text(bootstrap.replace('Vary: Accept-Encoding', 'Vary: Accept-ENCODING'))
    Path(work, 'template.php').write_text(template.replace('<img', '<p>matches:<?php echo (int) $GLOBALS["wp_query"]->found_posts; ?></p><img'))
    for state, count in (('MISS', b'0'), ('HIT', b'0')):
        headers, body = response(script, 'listing')
        assert headers['X-Orchard-Cache'] == state and b'<p>matches:' + count + b'</p>' in body, (state, headers, body[:300])
    wp(f'update_post_meta({record}, "orchard_featured", "yes");')
    headers, body = response(script, 'listing')
    assert headers['X-Orchard-Cache'] == 'MISS' and b'<p>matches:1</p>' in body, ('An empty listing missed its first match', headers, body[:300])
    wp(f'delete_post_meta({record}, "orchard_featured");')
    headers, body = response(script, 'overlap')
    assert b'<p>matches:0</p>' in body, (headers, body[:300])
    headers, body = response(script, 'listing')
    assert headers['X-Orchard-Cache'] == 'MISS' and b'<p>matches:1</p>' in body, ('A render overlapping the write was cached', headers, body[:300])
    wp(f'wp_delete_post({record}, true);')
    draft = wp('echo wp_insert_post(array("post_title" => "Draft hours", "post_status" => "draft"));')
    os.environ["ORCHARD_DRAFT"] = draft
    wp(f'update_post_meta({draft}, "opening_hours", "old hours");')
    Path(work, 'index.php').write_text(bootstrap.replace('Vary: Accept-Encoding', 'Vary: aCCEPT-encoding'))
    Path(work, 'template.php').write_text(template.replace('<img', '<p><?php echo esc_html( $GLOBALS["orchard_fixture_hours"] ); ?></p><img'))
    headers, body = response(script, 'draft-overlap')
    assert b'<p>old hours</p>' in body, (headers, body[:300])
    headers, body = response(script, 'draft-read')
    assert headers['X-Orchard-Cache'] == 'MISS' and b'<p>new hours</p>' in body, ('A render that read a draft field before an edit was cached', headers, body[:300])
    headers, body = response(script, 'draft-read')
    assert headers['X-Orchard-Cache'] == 'HIT' and b'<p>new hours</p>' in body, (headers, body[:300])
    wp(f'wp_delete_post({draft}, true);')
    # Standard delivery must bypass on mismatched or spoofing forwarding/method-override headers.
    Path(work, 'index.php').write_text(bootstrap)
    Path(work, 'template.php').write_text(template)
    for bad_header in (
        {'HTTP_X_FORWARDED_PROTO': 'http'},
        {'HTTP_CF_VISITOR': '{"scheme":"http"}'},
        {'HTTP_X_FORWARDED_PORT': '8443'},
        {'HTTP_FORWARDED': 'for=192.0.2.1;proto=http'},
        {'HTTP_X_HOST': 'spoof.invalid'},
        {'HTTP_X_ORIGINAL_HOST': 'spoof.invalid'},
        {'HTTP_X_FORWARDED_PREFIX': '/alt'},
        {'HTTP_X_FORWARDED_SCHEME': 'http'},
        {'HTTP_X_METHOD_OVERRIDE': 'POST'},
        {'HTTP_X_HTTP_METHOD': 'DELETE'},
    ):
        headers, _ = response(script, 'normal', extra=bad_header)
        assert headers['X-Orchard-Cache'] == 'BYPASS', (bad_header, headers)
    # Templates that branch on wp_is_mobile() must not store a single shared HTML variant.
    wp('orchard_page_cache_content_changed();')
    Path(work, 'template.php').write_text(template.replace('<img', '<?php echo wp_is_mobile() ? "<p>mobile</p>" : "<p>desktop</p>"; ?><img'))
    headers, body = response(script, 'normal')
    assert headers['X-Orchard-Cache'] == 'BYPASS' and headers['X-Orchard-Bypass'] == 'mobile' and b'<p>mobile</p>' in body, (headers, body[:300])
    # A plugin that calls wp_is_mobile() before plugins_loaded (e.g. during plugin loading) and reuses the stored boolean must also bypass.
    wp('orchard_page_cache_content_changed();')
    early_mobile_bootstrap = bootstrap.replace(
        "add_action( 'plugins_loaded', static function () {",
        "add_action( 'plugin_loaded', static function () {\n"
        "    if ( getenv( 'ORCHARD_CASE' ) === 'early-mobile' && ! isset( $GLOBALS['orchard_early_mobile'] ) ) {\n"
        "        $GLOBALS['orchard_early_mobile'] = ( 0 === did_action( 'plugins_loaded' ) ) && wp_is_mobile();\n"
        "    }\n"
        "} );\nadd_action( 'plugins_loaded', static function () {",
    )
    Path(work, 'index.php').write_text(early_mobile_bootstrap)
    Path(work, 'template.php').write_text(template.replace('<img', '<?php echo ! empty( $GLOBALS["orchard_early_mobile"] ) ? "<p>early-mobile</p>" : "<p>early-desktop</p>"; ?><img'))
    headers, body = response(script, 'early-mobile')
    assert headers['X-Orchard-Cache'] == 'BYPASS' and headers['X-Orchard-Bypass'] == 'mobile' and b'<p>early-mobile</p>' in body, (headers, body[:300])
    # With Cloudflare edge enabled, cover both plain and pretty permalinks explicitly so the fixture is portable.
    edge_bootstrap = bootstrap.replace("'edge' => 0", "'edge' => 1")
    saved_permalinks = wp("echo get_option('permalink_structure', '');")
    try:
        # Plain permalinks: /?feed=rss2 serves the feed directly with Cloudflare-CDN-Cache-Control: no-store.
        wp("update_option('permalink_structure', ''); flush_rewrite_rules(false);")
        Path(work, 'index.php').write_text(edge_bootstrap)
        plain_headers, _ = response(script, 'normal', '/?feed=rss2')
        assert not (plain_headers['Status'] or '').startswith('301') and plain_headers['Cloudflare-CDN-Cache-Control'] == 'no-store', plain_headers
        # Pretty permalinks: /feed/ serves the feed with no-store, while /?feed=rss2 returns a 301 redirect without X-Orchard-Cache.
        wp("update_option('permalink_structure', '/%postname%/'); flush_rewrite_rules(false);")
        pretty_headers, _ = response(script, 'normal', '/feed/')
        assert not (pretty_headers['Status'] or '').startswith('301') and pretty_headers['Cloudflare-CDN-Cache-Control'] == 'no-store', pretty_headers
        redirect_headers, _ = response(script, 'normal', '/?feed=rss2')
        assert (redirect_headers['Status'] or '').startswith('301') and (redirect_headers['Location'] or '').endswith('/feed/') and redirect_headers['X-Orchard-Cache'] is None, redirect_headers
    finally:
        wp("update_option('permalink_structure', " + repr(saved_permalinks) + "); flush_rewrite_rules(false);")
    # Authenticated REST and AJAX requests register shutdown edge purges; unauthenticated AJAX does not.
    assert wp("add_filter('wp_doing_ajax', '__return_true'); remove_action('shutdown', 'orchard_page_cache_purge_edge', PHP_INT_MAX); orchard_page_cache_request_purge(); $has = (int) (bool) has_action('shutdown', 'orchard_page_cache_purge_edge'); remove_action('shutdown', 'orchard_page_cache_purge_edge', PHP_INT_MAX); echo $has;") == '0'
    assert wp("$admins = get_users(array('role'=>'administrator','fields'=>'ID','number'=>1)); wp_set_current_user($admins[0]); add_filter('wp_doing_ajax', '__return_true'); remove_action('shutdown', 'orchard_page_cache_purge_edge', PHP_INT_MAX); orchard_page_cache_request_purge(); $has = (int) (bool) has_action('shutdown', 'orchard_page_cache_purge_edge'); remove_action('shutdown', 'orchard_page_cache_purge_edge', PHP_INT_MAX); echo $has;") == '1'
    assert wp("define('REST_REQUEST', true); $admins = get_users(array('role'=>'administrator','fields'=>'ID','number'=>1)); wp_set_current_user($admins[0]); remove_action('shutdown', 'orchard_page_cache_purge_edge', PHP_INT_MAX); orchard_page_cache_request_purge(); $has = (int) (bool) has_action('shutdown', 'orchard_page_cache_purge_edge'); remove_action('shutdown', 'orchard_page_cache_purge_edge', PHP_INT_MAX); echo $has;") == '1'

    # Exercise the installed drop-in at the normal WordPress bootstrap hook and default path.
    script.write_text(bootstrap.replace("define( 'ORCHARD_CACHE_DIR', __DIR__ );", ""))
    Path(work, 'template.php').write_text(template)
    wp("orchard_page_cache_content_changed(); orchard_page_cache_sync_early(true);")
    try:
        for state in ('MISS', 'EARLY-HIT'):
            headers, body = response(script, 'normal')
            assert headers['X-Orchard-Cache'] == state and b'/apple.png' in body, (headers, body[:300])
        # Keep a published entry on disk as the configured scope changes, so each read must check the current rule.
        wp("orchard_page_cache_content_changed();")
        for managed, site_wide, edge_paths, early_paths, expected in (
            (1, 0, '/edge/', '/', 'EARLY-HIT'),
            (1, 0, '/', '/', 'HIT'),
            (1, 1, '', '/', 'HIT'),
            (0, 0, '/edge/', '/', 'HIT'),
            (1, 0, '/edge/', '/other/', 'HIT'),
        ):
            settings = (f"'edge' => 1, 'manage_rules' => {managed}, 'all_public_routes' => {site_wide}, "
                        f"'edge_paths' => '{edge_paths}', 'early_paths' => '{early_paths}'")
            script.write_text(bootstrap.replace("define( 'ORCHARD_CACHE_DIR', __DIR__ );", "")
                              .replace("'early_paths' => '/', 'edge' => 0", settings))
            if expected == 'EARLY-HIT':
                cold, rendered = response(script, 'normal')
                assert cold['X-Orchard-Cache'] == 'MISS' and b'/apple.png' in rendered, cold
            warm, replayed = response(script, 'normal')
            assert warm['X-Orchard-Cache'] == expected and replayed == rendered, (settings, warm)
            if expected == 'EARLY-HIT':
                assert warm['Cloudflare-CDN-Cache-Control'] == 'no-store', warm
        check_managed_edge(script)
        check_fast_bootstrap(script)
    finally:
        wp("orchard_page_cache_sync_early(false);")

    script.write_text(bootstrap)
    wp("orchard_page_cache_content_changed();")
    for _ in range(2):
        headers, body = response(script, 'stream')
        assert headers['X-Orchard-Cache'] == 'BYPASS' and b'<img src="/apple.png">' in body, (headers, body[:300])
print("CGI checks passed for MISS, HIT, EARLY-HIT, browser headers, omitted body tag, maintenance status and metadata listings.")
