"""Run with ORCHARD_TEST_SITE=disposable python3 freshness.py /path/to/test-wordpress.

Requires php-cgi, an active Orchard Page Cache and an unused advanced-cache.php slot.
Each request boots WordPress in its own process. No network service is required.
"""
from email.parser import BytesParser
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import time

UA = ("Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 "
      "(KHTML, like Gecko) Version/27.2 Mobile/15E148 Safari/604.1")
if os.environ.get("ORCHARD_TEST_SITE") != "disposable":
    sys.exit("Requires a disposable WordPress installation")
site = Path(sys.argv[1]).resolve()
if (site / "wp-content/advanced-cache.php").exists():
    sys.exit("Requires an unused advanced-cache.php slot")

common = """<?php
define('WP_CACHE', getenv('ORCHARD_MODE') === 'early');
define('ORCHARD_CACHE_DIR', __DIR__);
require_once getenv('ORCHARD_WP') . '/wp-includes/plugin.php';
add_filter('pre_http_request', static function () { return new WP_Error('offline'); });
add_filter('pre_option_home', static function () { return 'https://orchard.invalid'; });
if (getenv('ORCHARD_TEST_PAGE_EDIT')) {
    add_filter('pre_option_posts_per_page', static function () { return 1; });
    add_filter('post_search_columns', static function ($columns, $search) {
        if ($search === 'paper comet' && getenv('ORCHARD_HOME_READER') === 'rank-search') {
            return array('post_excerpt');
        }
        return $search === 'orchardfixturekeyword' && getenv('ORCHARD_HOME_READER') === 'title-search'
            ? array('post_title') : $columns;
    }, 10, 2);
    add_filter('query_loop_block_query_vars', static function ($args) {
        if (getenv('ORCHARD_HOME_READER') === 'rank-search') {
            $args['post_type'] = array('any');
        } elseif (getenv('ORCHARD_HOME_READER') === 'tax-search') {
            $args['post_type'] = '';
            $args['tax_query'] = array(array('taxonomy'=>'fixture_page_topic', 'field'=>'slug', 'terms'=>'feed'));
        } elseif (getenv('ORCHARD_HOME_READER') === 'date-list') {
            $args['post__in'] = array((int)getenv('ORCHARD_OTHER_ID'));
            $args['date_query'] = array(array('column'=>'post_modified_gmt', 'after'=>'2020-01-01'));
        }
        return $args;
    });
    add_action('init', static function () { register_taxonomy('fixture_page_topic', 'page', array('public'=>true)); });
}
add_action('wp', static function () {
    if (getenv('ORCHARD_HOME_READER') === 'body' && is_home() && !is_paged()) {
        $GLOBALS['fixture_feed_body'] = get_the_content(null, false, (int)getenv('ORCHARD_OTHER_ID'));
    }
});
add_filter('pre_option_show_on_front', static function () { return 'posts'; });
add_filter('pre_option_permalink_structure', static function () { return '/%category%/%postname%/'; });
add_action('init', static function () {
    register_post_type('fixture_bulletin', array('public'=>true, 'show_in_rest'=>true,
        'has_archive'=>true, 'rewrite'=>array('slug'=>'fixture-bulletins', 'with_front'=>false)));
});
add_filter('pre_option_orchard_page_cache_settings', static function () {
    return array('excluded_campaign_tags' => getenv('ORCHARD_EXCLUDED_TAGS') ?: '', 'early' => 1, 'early_paths' => implode(PHP_EOL, array('/', '/fixture-bulletins/', getenv('ORCHARD_OTHER_PATH'), getenv('ORCHARD_LIST_PATH'))), 'edge' => (int)(getenv('ORCHARD_TEST_PAGE_EDIT') && PHP_SAPI === 'cli'), 'preload' => 0,
        'recent_warm' => 0, 'ttl' => 0, 'media' => 0);
});
"""
template = """<html><head><title>Public index</title></head><body>
<?php
file_put_contents(__DIR__.'/renders', "1", FILE_APPEND);
echo is_user_logged_in() ? '<p>Member view</p>' : '<p>Guest view</p>';
echo isset($_COOKIE['display_mode']) || isset($_GET['compact']) ? '<p>Compact</p>' : '<p>Default</p>';
wp_nav_menu(array('menu' => (int) getenv('ORCHARD_MENU'), 'fallback_cb' => false));
while (have_posts()) { the_post(); echo '<article>' . esc_html(get_the_title()) . '</article>'; }
if (getenv('ORCHARD_TEST_PAGE_EDIT')) {
    $feed = (int)getenv('ORCHARD_OTHER_ID');
    if (is_home() && !is_paged()) {
        $reader = getenv('ORCHARD_HOME_READER');
        if ($reader === 'body') {
            echo $GLOBALS['fixture_feed_body'];
        } elseif ($reader === 'date') {
            echo esc_html(get_the_modified_date('Y-m-d H:i:s', $feed));
        } elseif ($reader === 'time') {
            echo esc_html(get_the_modified_time('Y-m-d H:i:s', $feed));
        } elseif ($reader === 'direct') {
            echo esc_html(get_post_modified_time('Y-m-d H:i:s', false, $feed));
        } elseif (in_array($reader, array('modified-list', 'title-list', 'keyword-list', 'title-search', 'rank-search', 'tax-search', 'date-list'), true)) {
            $query = array('postType'=>'page', 'perPage'=>1, 'inherit'=>false, 'order'=>'desc',
                'orderBy'=>$reader === 'modified-list' ? 'modified' : 'title');
            if ($reader === 'rank-search') {
                $query['search'] = 'paper comet';
                $query['orderBy'] = 'relevance';
            } elseif (in_array($reader, array('keyword-list', 'title-search', 'tax-search'), true)) {
                $query['search'] = 'orchardfixturekeyword';
            }
            echo do_blocks('<!-- wp:query '.wp_json_encode(array('query'=>$query)).' -->'
                .'<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --><!-- /wp:query -->');
        } else {
            $link = array('kind'=>'post-type', 'type'=>'page', 'id'=>$feed, 'label'=>'Bound feed link',
                'url'=>'https://orchard.invalid/unbound-url/',
                'metadata'=>array('bindings'=>array('url'=>array('source'=>'core/post-data', 'args'=>array('field'=>'link')))));
            echo do_blocks('<!-- wp:navigation-link '.wp_json_encode($link).' /-->');
        }
    }
    echo '<a href="'.esc_url(get_permalink($feed)).'">Feed</a>';
    if (is_page($feed) || (is_page((int)getenv('ORCHARD_LIST_ID')) && get_post_field('post_content', get_queried_object_id()) !== 'Removed feed')) {
        echo getenv('ORCHARD_MODE') === 'early' ? get_the_excerpt($feed) : get_the_content(null, false, $feed);
    }
}
if (is_page((int)getenv('ORCHARD_LIST_ID'))) {
    echo esc_html(implode(', ', get_terms(array('taxonomy'=>'category', 'hide_empty'=>false, 'fields'=>'names'))));
    echo esc_html(get_term_meta((int)get_option('default_category'), 'fixture_color', true));
    echo esc_html(get_comment_meta((int)getenv('ORCHARD_COMMENT'), 'fixture_rating', true));
    echo esc_html(get_user_meta((int)getenv('ORCHARD_USER'), 'fixture_avatar', true));
    echo esc_html(get_user_meta((int)getenv('ORCHARD_USER'), 'directory-settings', true));
    echo esc_html(get_user_meta((int)getenv('ORCHARD_USER'))['dismissed_wp_pointers'][0] ?? '');
    echo esc_html(get_post_meta((int)getenv('ORCHARD_OTHER_ID'), 'fixture_price', true)); echo do_blocks(get_post_field('post_content', get_queried_object_id())); }
?>
</body></html>"""


def run_mode(work, mode):
    env = dict(os.environ, ORCHARD_WP=str(site), ORCHARD_MODE=mode)
    def wp(code):
        return subprocess.check_output(
            ['php', '-r', "require $argv[1]; require getenv('ORCHARD_WP').'/wp-load.php'; " + code,
             str(work / 'common.php')], env=env, text=True).strip()

    def visit(label, expected_cache, *markers, cookie="", absent=(), ordered=(), path='/'):
        request = dict(env, REDIRECT_STATUS='200', REQUEST_METHOD='GET', REQUEST_URI=path,
                       SCRIPT_NAME='/index.php', SCRIPT_FILENAME=str(work / 'index.php'),
                       QUERY_STRING=path.partition('?')[2], DOCUMENT_ROOT=str(site), HTTP_HOST='orchard.invalid', HTTPS='on',
                       SERVER_NAME='orchard.invalid', SERVER_PORT='443', SERVER_PROTOCOL='HTTP/1.1',
                       HTTP_ACCEPT='text/html', HTTP_USER_AGENT=UA)
        if cookie:
            request['HTTP_COOKIE'] = cookie
        counter = work / 'renders'
        previous = counter.stat().st_size if counter.exists() else 0
        raw = subprocess.check_output(['php-cgi'], env=request)
        renders = counter.stat().st_size - previous if counter.exists() else 0
        head, body = raw.split(b'\r\n\r\n', 1)
        headers = BytesParser().parsebytes(head)
        state = headers.get('X-Orchard-Cache')
        assert headers.get('Status', '200').startswith('200') and b'</html>' in body
        missing = [m for m in markers if m.encode() not in body]
        stale = [m for m in absent if m.encode() in body]
        assert state == expected_cache and not missing and not stale, (
            f'{mode} {label}: expected {expected_cache}, got {state}; missing={missing}, stale={stale}, renders={renders}')
        positions = [body.index(marker.encode()) for marker in ordered]
        assert positions == sorted(positions), (label, ordered, positions)
        assert renders == int(expected_cache in ('MISS', 'BYPASS')), (label, state, renders)
        print(f'{mode} {label}: {state}, body OK, renders={renders}')

    setup = wp("""
        $menu = wp_create_nav_menu('Fixture ' . wp_generate_uuid4());
        $item = wp_update_nav_menu_item($menu, 0, array('menu-item-type'=>'custom',
            'menu-item-url'=>home_url('/guide/'), 'menu-item-title'=>'Original menu label', 'menu-item-status'=>'publish'));
        $id = wp_insert_post(array('post_title'=>'Original article title', 'post_status'=>'publish'));
        $user = wp_insert_user(array('user_login'=>wp_generate_uuid4(), 'user_pass'=>wp_generate_password(), 'role'=>'subscriber'));
        $other = wp_insert_post(array('post_type'=>'page', 'post_title'=>'Independent fixture page',
            'post_name'=>'independent-'.wp_generate_uuid4(), 'post_status'=>'publish'));
        $list = wp_insert_post(array('post_type'=>'page', 'post_title'=>'Directory fixture', 'post_content'=>'<!-- wp:page-list /-->',
            'post_name'=>'directory-'.wp_generate_uuid4(), 'post_status'=>'publish'));
        flush_rewrite_rules(false);
        echo wp_json_encode(array($menu, $item, $id, $user, LOGGED_IN_COOKIE.'='.wp_generate_auth_cookie($user, time()+600, 'logged_in'),
            $other, wp_parse_url(get_permalink($other), PHP_URL_PATH), $list, wp_parse_url(get_permalink($list), PHP_URL_PATH)));
    """)
    menu, item, post, user, cookie, other, other_path, directory, directory_path = json.loads(setup)
    comment = int(wp(f"echo wp_insert_comment(array('comment_post_ID'=>{post}, 'comment_approved'=>1));"))
    env.update(ORCHARD_USER=str(user), ORCHARD_COMMENT=str(comment), ORCHARD_MENU=str(menu), ORCHARD_ITEM=str(item), ORCHARD_POST=str(post), ORCHARD_OTHER_PATH=other_path,
               ORCHARD_OTHER_ID=str(other), ORCHARD_LIST_ID=str(directory), ORCHARD_LIST_PATH=directory_path)
    hit = 'EARLY-HIT' if mode == 'early' else 'HIT'
    try:
        if mode == 'early':
            wp("orchard_page_cache_sync_early(true);")
            assert (site / 'wp-content/advanced-cache.php').is_file()
        env['ORCHARD_TEST_PAGE_EDIT'] = '1'
        visit('cold', 'MISS', 'Original menu label', 'Original article title', 'Guest view', 'Default')
        visit('warm', hit, 'Original menu label', 'Original article title', 'Guest view', 'Default')
        archive_page = '/page/2/'
        queued = "echo wp_json_encode(array_map(static function ($r) { return wp_parse_url(json_decode($r->option_value, true)['url'], PHP_URL_PATH); }, orchard_page_cache_jobs('purge', 500)));"
        visit('brief archive before feed edit', 'MISS', path=archive_page)
        visit('feed before edit', 'MISS', path=other_path)
        visit('reader before edit', 'MISS', path=directory_path)
        wp("foreach (orchard_page_cache_jobs('purge', 500) as $job) { orchard_page_cache_ack($job); }")
        # Plugins may attach runtime data to one WP_Post snapshot between save callbacks.
        wp("add_action('wp_after_insert_post', static function ($id, $post, $update, $before) { "
           "if ($before && $post->post_type === 'page') { $before->fixture_runtime_data = 'loaded'; } "
           "}, 9, 4); " + f"wp_update_post(array('ID'=>{other}, 'post_content'=>'Fresh feed body'));")
        targets = set(json.loads(wp(queued)))
        assert targets == {other_path, directory_path}, (mode, 'feed edit', targets)
        visit('updated feed', 'MISS', 'Fresh feed body', path=other_path)
        visit('updated feed reader', 'MISS', 'Fresh feed body', path=directory_path)
        visit('home with bound link after feed edit', hit, 'Bound feed link', other_path, absent=('unbound-url',))
        visit('brief archive after feed edit', 'HIT', path=archive_page)
        wp(f"wp_update_post(array('ID'=>{directory}, 'post_content'=>'Removed feed'));")
        visit('former reader without embed', 'MISS', path=directory_path, absent=('Fresh feed body',))
        wp("foreach (orchard_page_cache_jobs('purge', 500) as $job) { orchard_page_cache_ack($job); }")
        wp(f"wp_update_post(array('ID'=>{other}, 'post_content'=>'Second feed update'));")
        targets = set(json.loads(wp(queued)))
        assert targets == {other_path}, (mode, 'former reader', targets)
        visit('former reader after feed edit', hit, path=directory_path, absent=('Second feed update',))
        wp(f"wp_update_post(array('ID'=>{directory}, 'post_content'=>'<!-- wp:page-list /-->'));")
        readers = {
            'body': f"echo get_post_field('post_content', {other}, 'raw');",
            'date': f"echo get_the_modified_date('Y-m-d H:i:s', {other});",
            'time': f"echo get_the_modified_time('Y-m-d H:i:s', {other});",
            'direct': f"echo get_post_modified_time('Y-m-d H:i:s', false, {other});",
        }
        for reader, marker in readers.items():
            env['ORCHARD_HOME_READER'] = reader
            # Changing the fixture template requires a fresh homepage render.
            wp("orchard_page_cache_invalidate_urls(array(home_url('/')));")
            old_value = wp(marker)
            visit(f'{reader} reader before edit', 'MISS', old_value)
            visit(f'warm {reader} reader before edit', hit, old_value)
            wp("foreach (orchard_page_cache_jobs('purge', 500) as $job) { orchard_page_cache_ack($job); }")
            if reader != 'body':
                time.sleep(1.1)  # WordPress stores modification times to the second.
            wp(f"wp_update_post(array('ID'=>{other}, 'post_content'=>'Updated for {reader} reader'));")
            new_value = wp(marker)
            assert new_value != old_value and '/' in json.loads(wp(queued)), (mode, reader)
            visit(f'{reader} reader after edit', 'MISS', new_value, absent=(old_value,))
            visit(f'warm {reader} reader after edit', hit, new_value, absent=(old_value,))
        env['ORCHARD_HOME_READER'] = 'modified-list'
        wp("orchard_page_cache_invalidate_urls(array(home_url('/')));")
        time.sleep(1.1)
        wp(f"wp_update_post(array('ID'=>{directory}, 'post_content'=>'<!-- wp:page-list /-->'));")
        first_title = wp(f"echo get_the_title({directory});")
        new_title = wp(f"echo get_the_title({other});")
        visit('modified page listing', 'MISS', first_title, absent=(new_title,))
        visit('warm modified page listing', hit, first_title, absent=(new_title,))
        wp("foreach (orchard_page_cache_jobs('purge', 500) as $job) { orchard_page_cache_ack($job); }")
        time.sleep(1.1)
        wp(f"wp_update_post(array('ID'=>{other}, 'post_content'=>'Moves into first place'));")
        assert '/' in json.loads(wp(queued)), (mode, 'modified page listing missing from purge')
        visit('edited page enters modified listing', 'MISS', new_title, absent=(first_title,))
        visit('warm reordered listing', hit, new_title, absent=(first_title,))

        env['ORCHARD_HOME_READER'] = 'title-list'
        wp("orchard_page_cache_invalidate_urls(array(home_url('/')));")
        visit('listing ordered by title', 'MISS')
        wp("foreach (orchard_page_cache_jobs('purge', 500) as $job) { orchard_page_cache_ack($job); }")
        time.sleep(1.1)
        wp(f"wp_update_post(array('ID'=>{other}, 'post_content'=>'Same title order'));")
        assert '/' not in json.loads(wp(queued)), (mode, 'title listing queued after body edit')
        visit('title listing after body edit', hit)
        # Pin both modification timestamps so only the edited search field can invalidate the listing.
        def edit_search_field(field, value):
            wp(f"$page=get_post({other}); "
               "add_filter('wp_insert_post_data', static function ($data) use ($page) { "
               "$data['post_modified']=$page->post_modified; $data['post_modified_gmt']=$page->post_modified_gmt; "
               "return $data; }); "
               f"wp_update_post(array('ID'=>{other}, '{field}'=>'{value}'));")

        env['ORCHARD_HOME_READER'] = 'keyword-list'
        wp("orchard_page_cache_invalidate_urls(array(home_url('/')));")
        visit('empty keyword listing', 'MISS', absent=(new_title,))
        visit('warm empty keyword listing', hit, absent=(new_title,))
        for field in ('post_content', 'post_excerpt'):
            wp("foreach (orchard_page_cache_jobs('purge', 500) as $job) { orchard_page_cache_ack($job); }")
            edit_search_field(field, 'orchardfixturekeyword')
            assert '/' in json.loads(wp(queued)), (mode, field, 'keyword entry missing from purge')
            visit(f'{field} enters keyword listing', 'MISS', new_title)
            visit(f'warm keyword match in {field}', hit, new_title)
            wp("foreach (orchard_page_cache_jobs('purge', 500) as $job) { orchard_page_cache_ack($job); }")
            edit_search_field(field, 'No longer matches')
            assert '/' in json.loads(wp(queued)), (mode, field, 'keyword removal missing from purge')
            visit(f'{field} leaves keyword listing', 'MISS', absent=(new_title,))
            visit(f'warm keyword listing after {field} removal', hit, absent=(new_title,))

        env['ORCHARD_HOME_READER'] = 'title-search'
        wp("orchard_page_cache_invalidate_urls(array(home_url('/')));")
        visit('keyword limited to titles', 'MISS', absent=(new_title,))
        wp("foreach (orchard_page_cache_jobs('purge', 500) as $job) { orchard_page_cache_ack($job); }")
        edit_search_field('post_content', 'orchardfixturekeyword')
        assert '/' not in json.loads(wp(queued)), (mode, 'title-only search queued on body edit')
        visit('title-only search after body edit', hit, absent=(new_title,))
        env['ORCHARD_HOME_READER'] = 'tax-search'
        wp(f"wp_set_object_terms({other}, 'feed', 'fixture_page_topic');")
        edit_search_field('post_content', 'Unmatched')
        wp("orchard_page_cache_invalidate_urls(array(home_url('/')));")
        visit('empty implicit page taxonomy search', 'MISS', absent=(new_title,))
        visit('warm implicit page taxonomy search', hit, absent=(new_title,))
        edit_search_field('post_content', 'orchardfixturekeyword')
        visit('page enters implicit taxonomy search', 'MISS', new_title)

        env['ORCHARD_HOME_READER'] = 'rank-search'
        for page, year in ((other, 2019), (directory, 2021)):
            wp(f"wp_update_post(array('ID'=>{page}, 'post_date'=>'{year}-01-01 00:00:00', "
               "'post_excerpt'=>'paper with comet'));")
        wp("orchard_page_cache_invalidate_urls(array(home_url('/')));")
        visit('excerpt matches ordered by relevance', 'MISS', first_title, absent=(new_title,))
        visit('warm relevance listing', hit, first_title, absent=(new_title,))
        edit_search_field('post_content', 'paper comet')
        visit('body phrase changes top excerpt match', 'MISS', new_title, absent=(first_title,))

        env['ORCHARD_HOME_READER'] = 'date-list'
        def set_modified_gmt(year):
            wp(f"add_filter('wp_insert_post_data', static function ($data) {{ "
               f"$data['post_modified_gmt']='{year}-01-01 00:00:00'; return $data; }}); "
               f"wp_update_post(array('ID'=>{other}, 'post_content'=>'Edited in {year}'));")
        set_modified_gmt(2019)
        wp("orchard_page_cache_invalidate_urls(array(home_url('/')));")
        visit('outside modified date range', 'MISS', absent=(new_title,))
        visit('warm modified date range', hit, absent=(new_title,))
        set_modified_gmt(2021)
        visit('page enters modified date range', 'MISS', new_title)
        set_modified_gmt(2019)
        visit('page leaves modified date range', 'MISS', absent=(new_title,))

        del env['ORCHARD_HOME_READER']
        new_brief = int(wp("echo wp_insert_post(array('post_status'=>'publish','post_title'=>'New public brief'));"))
        try:
            targets = set(json.loads(wp(queued)))
            assert {'/', archive_page} <= targets, (mode, 'post publication', targets)
            visit('home after brief publication', 'MISS', 'New public brief')
            visit('archive after brief publication', 'MISS', path=archive_page)
        finally:
            wp(f"wp_delete_post({new_brief}, true);")
            del env['ORCHARD_TEST_PAGE_EDIT']
        visit('home after removing new brief', 'MISS', 'Original article title')
        visit('preference', 'BYPASS', 'Guest view', 'Compact', cookie='display_mode=compact', absent=('Default</p>',))
        visit('signed in', 'BYPASS', 'Member view', cookie=cookie, absent=('Guest view',))
        visit('campaign', hit, 'Guest view', 'Default', path='/?utm_source=fixture')
        for tag in ('mtm_campaign', 'pk_campaign', 'mc_cid'):
            visit(tag, hit, 'Guest view', 'Default', path='/?' + tag + '=fixture')
        matomo = [prefix + field for prefix in ('mtm_', 'pk_') for field in ('source', 'medium', 'campaign', 'keyword', 'cid', 'content')]
        visit('combined campaign tags', hit, 'Guest view', 'Default', path='/?' + '&'.join(tag + '=fixture' for tag in matomo + ['mc_cid']))
        visit('subscriber parameter', 'BYPASS', 'Guest view', path='/?mc_cid=fixture&mc_eid=reader')
        visit('campaign with functional query', 'BYPASS', 'Compact', path='/?mtm_campaign=fixture&compact=1')
        env['ORCHARD_EXCLUDED_TAGS'] = 'mc_cid'
        visit('excluded campaign', 'BYPASS', 'Guest view', path='/?mc_cid=fixture&utm_source=fixture')
        visit('enabled alongside exclusion', hit, 'Guest view', path='/?mtm_campaign=fixture')
        del env['ORCHARD_EXCLUDED_TAGS']
        visit('functional query', 'BYPASS', 'Guest view', 'Compact', path='/?compact=1', absent=('Default</p>',))
        visit('guest again', hit, 'Guest view', 'Default', absent=('Member view', 'Compact</p>'))
        wp("wp_update_post(array('ID'=>(int)getenv('ORCHARD_POST'),'post_title'=>'Edited article title'));")
        visit('first after article edit', 'MISS', 'Edited article title', absent=('Original article title',))
        visit('warm after article edit', hit, 'Edited article title')
        wp("Orchard_Page_Store::collect();")
        visit('warm after cleanup', hit, 'Edited article title')
        wp("""wp_update_nav_menu_item((int)getenv('ORCHARD_MENU'), (int)getenv('ORCHARD_ITEM'), array(
            'menu-item-type'=>'custom', 'menu-item-url'=>home_url('/guide/'),
            'menu-item-title'=>'Edited menu label', 'menu-item-status'=>'publish'));""")
        visit('first after menu edit', 'MISS', 'Edited menu label', absent=('Original menu label',))
        visit('warm after menu edit', hit, 'Edited menu label')
        wp("wp_delete_post((int)getenv('ORCHARD_ITEM'), true);")
        visit('first after menu item deletion', 'MISS', 'Edited article title', absent=('Edited menu label',))
        link_id = wp("""echo wp_update_nav_menu_item((int)getenv('ORCHARD_MENU'), 0, array(
            'menu-item-type'=>'post_type', 'menu-item-object'=>'post', 'menu-item-object-id'=>(int)getenv('ORCHARD_POST'),
            'menu-item-status'=>'publish'));""")
        visit('first after adding linked item', 'MISS', '>Edited article title</a>')
        visit('linked menu cold', 'MISS', 'Independent fixture page', '>Edited article title</a>', path=other_path)
        visit('linked menu warm', hit, '>Edited article title</a>', path=other_path)
        new_url = wp("""wp_update_post(array('ID'=>(int)getenv('ORCHARD_POST'),
            'post_title'=>'Renamed menu destination', 'post_name'=>'destination-'.wp_generate_uuid4()));
            echo get_permalink((int)getenv('ORCHARD_POST'));""")
        visit('first after linked post edit', 'MISS', '>Renamed menu destination</a>', f'href="{new_url}"',
              path=other_path, absent=('>Edited article title</a>',))
        visit('linked menu warm again', hit, '>Renamed menu destination</a>', path=other_path)
        env['ORCHARD_LINK'] = str(int(link_id))
        wp("""wp_update_nav_menu_item((int)getenv('ORCHARD_MENU'), (int)getenv('ORCHARD_LINK'), array(
            'menu-item-type'=>'post_type', 'menu-item-object'=>'post', 'menu-item-object-id'=>(int)getenv('ORCHARD_POST'),
            'menu-item-title'=>'Fixed navigation label', 'menu-item-status'=>'publish'));""")
        visit('fixed label cold', 'MISS', '>Fixed navigation label</a>', path=other_path)
        visit('fixed label warm', hit, '>Fixed navigation label</a>', path=other_path)
        wp("""wp_update_post(array('ID'=>(int)getenv('ORCHARD_POST'), 'post_title'=>'Article-only change'));""")
        visit('first after fixed-label title edit', hit, '>Fixed navigation label</a>', f'href="{new_url}"',
              path=other_path, absent=('Article-only change',))
        moved_url = wp("""wp_update_post(array('ID'=>(int)getenv('ORCHARD_POST'), 'post_name'=>'moved-'.wp_generate_uuid4()));
            echo get_permalink((int)getenv('ORCHARD_POST'));""")
        visit('first after fixed-label permalink edit', 'MISS', '>Fixed navigation label</a>', f'href="{moved_url}"',
              path=other_path, absent=(f'href="{new_url}"',))
        visit('warm before category change', hit, f'href="{moved_url}"', path=other_path)
        category, category_url = json.loads(wp("""$term = wp_insert_term(wp_generate_uuid4(), 'category');
            wp_set_object_terms((int)getenv('ORCHARD_POST'), array((int)$term['term_id']), 'category');
            echo wp_json_encode(array($term['term_id'], get_permalink((int)getenv('ORCHARD_POST'))));"""))
        try:
            assert category_url != moved_url
            visit('first after category permalink change', 'MISS', f'href="{category_url}"',
                  path=other_path, absent=(f'href="{moved_url}"',))
            visit('warm before membership change', hit, '>Fixed navigation label</a>', path=other_path)
            wp("""wp_remove_object_terms((int)getenv('ORCHARD_LINK'), (int)getenv('ORCHARD_MENU'), 'nav_menu');""")
            visit('first after removing menu membership', 'MISS', 'Independent fixture page',
                  path=other_path, absent=('>Fixed navigation label</a>',))
            visit('warm without menu item', hit, 'Independent fixture page', path=other_path)
            wp("""wp_add_object_terms((int)getenv('ORCHARD_LINK'), (int)getenv('ORCHARD_MENU'), 'nav_menu');""")
            visit('first after restoring menu membership', 'MISS', '>Fixed navigation label</a>', path=other_path)
        finally:
            wp(f"wp_delete_term({int(category)}, 'category');")
        first = int(wp("echo wp_insert_post(array('post_type'=>'fixture_bulletin', 'post_status'=>'publish', 'post_title'=>'First bulletin'));"))
        archive = '/fixture-bulletins/'
        try:
            visit('archive cold', 'MISS', 'First bulletin', path=archive, absent=('Second bulletin',))
            visit('archive warm', hit, 'First bulletin', path=archive, absent=('Second bulletin',))
            # WordPress REST commits the post row before a registered field can return an error.
            second = int(wp("""$admins = get_users(array('role'=>'administrator', 'fields'=>'ID', 'number'=>1));
                wp_set_current_user($admins[0]); rest_get_server();
                register_rest_field('fixture_bulletin', 'fixture_field', array('schema'=>array('type'=>'string'),
                    'update_callback'=>static function () { return new WP_Error('fixture_write_failure', 'Fixture field failed'); }));
                $request = new WP_REST_Request('POST', '/wp/v2/fixture_bulletin');
                $request->set_body_params(array('title'=>'Second bulletin', 'status'=>'publish',
                    'slug'=>'fixture-bulletin-'.wp_generate_uuid4(), 'fixture_field'=>'test'));
                $response = rest_do_request($request);
                if (!$response->is_error() || $response->as_error()->get_error_code() !== 'fixture_write_failure') {
                    throw new RuntimeException('Fixture did not reach the optional field handler');
                }
                $post = get_page_by_path($request->get_param('slug'), OBJECT, 'fixture_bulletin');
                if (!$post || $post->post_status !== 'publish') { throw new RuntimeException('Missing committed publication'); }
                echo $post->ID;"""))
            try:
                visit('first after committed publication', 'MISS', 'First bulletin', 'Second bulletin', path=archive)
                visit('warm after publication', hit, 'Second bulletin', path=archive)
            finally:
                wp(f"wp_delete_post({second}, true);")
            visit('first after bulletin deletion', 'MISS', 'First bulletin', path=archive, absent=('Second bulletin',))
        finally:
            wp(f"wp_delete_post({first}, true);")
        visit('directory cold', 'MISS', '>Independent fixture page</a>', path=directory_path)
        visit('directory warm', hit, '>Independent fixture page</a>', path=directory_path)
        visit('control cold', 'MISS', 'Independent fixture page', path=other_path)
        listed, url = json.loads(wp("""$id = wp_insert_post(array('post_type'=>'page', 'post_title'=>'Listed fixture',
            'post_name'=>'listed-'.wp_generate_uuid4(), 'post_status'=>'publish')); echo wp_json_encode(array($id,get_permalink($id)));"""))
        try:
            visit('first after listing added', 'MISS', '>Listed fixture</a>', f'href="{url}"', path=directory_path,
                  ordered=('>Independent fixture page</a>', '>Listed fixture</a>'))
            visit('control after listing added', hit, 'Independent fixture page', path=other_path)
            env['ORCHARD_LISTED'] = str(listed)
            wp("wp_update_post(array('ID'=>(int)getenv('ORCHARD_LISTED'), 'post_content'=>'New body only'));")
            visit('directory after body edit', hit, '>Listed fixture</a>', path=directory_path)
            wp("wp_update_post(array('ID'=>(int)getenv('ORCHARD_LISTED'), 'menu_order'=>-1));")
            visit('first after listing reordered', 'MISS', '>Listed fixture</a>', path=directory_path,
                  ordered=('>Listed fixture</a>', '>Independent fixture page</a>'))
            renamed = wp("""$id=(int)getenv('ORCHARD_LISTED'); wp_update_post(array('ID'=>$id,
                'post_title'=>'Renamed fixture', 'post_name'=>'renamed-'.wp_generate_uuid4())); echo get_permalink($id);""")
            visit('first after listing renamed', 'MISS', '>Renamed fixture</a>', f'href="{renamed}"',
                  path=directory_path, absent=('>Listed fixture</a>', f'href="{url}"'))
            moved = wp("""$id=(int)getenv('ORCHARD_LISTED'); wp_update_post(array('ID'=>$id,
                'post_parent'=>(int)getenv('ORCHARD_LIST_ID'))); echo get_permalink($id);""")
            assert moved != renamed
            visit('first after listing moved', 'MISS', '>Renamed fixture</a>', f'href="{moved}"',
                  path=directory_path, absent=(f'href="{renamed}"',))
            wp("wp_update_post(array('ID'=>(int)getenv('ORCHARD_LISTED'),'post_status'=>'draft'));")
            visit('first after listing hidden', 'MISS', '>Independent fixture page</a>', path=directory_path, absent=(moved, '>Renamed fixture</a>'))
            wp("wp_update_post(array('ID'=>(int)getenv('ORCHARD_LISTED'),'post_status'=>'publish'));")
            visit('first after listing restored', 'MISS', '>Renamed fixture</a>', f'href="{moved}"', path=directory_path)
        finally:
            wp(f"wp_delete_post({int(listed)}, true);")
        visit('first after listing deleted', 'MISS', '>Independent fixture page</a>', path=directory_path, absent=(moved, '>Renamed fixture</a>'))
        visit('directory warm after deletion', hit, '>Independent fixture page</a>', path=directory_path, absent=(moved, '>Renamed fixture</a>'))
        visit('control after listing deleted', hit, 'Independent fixture page', path=other_path)
        wp(f"update_post_meta({post}, 'fixture_price', 'Other price'); update_post_meta({other}, 'fixture_price', 'Price fixture 12');")
        visit('changed metadata dependency', 'MISS', 'Price fixture 12', path=directory_path)
        visit('warm metadata dependency', hit, 'Price fixture 12', path=directory_path)
        wp(f"update_post_meta({other}, 'fixture_admin_field', 'private note');")
        visit('unrelated metadata', hit, 'Price fixture 12', path=directory_path)
        assert wp(f"delete_post_meta_by_key('fixture_price'); echo (int)metadata_exists('post', {post}, 'fixture_price'), "
                  f"(int)metadata_exists('post', {other}, 'fixture_price');") == '00'
        visit('bulk post metadata deletion', 'MISS', path=directory_path, absent=('Price fixture 12',))
        term_name = f'Empty directory category {directory}'
        visit('warm before term creation', hit, path=directory_path, absent=(term_name,))
        term = int(wp(f"$term = wp_insert_term('{term_name}', 'category'); echo $term['term_id'];"))
        try:
            visit('new empty category', 'MISS', term_name, path=directory_path)
            visit('warm with new category', hit, term_name, path=directory_path)
        finally:
            wp(f"wp_delete_term({term}, 'category');")
        for kind, target, key in (('term', "(int)get_option('default_category')", 'fixture_color'),
                                  ('comment', comment, 'fixture_rating'), ('user', user, 'fixture_avatar'),
                                  ('user', user, 'directory-settings'), ('user', user, 'dismissed_wp_pointers')):
            for operation, value in (('add', 'Initial'), ('update', 'Edited'), ('delete', '')):
                marker = value + key
                args = f"{target}, '{key}'" + (f", '{marker}'" if value else "")
                wp(f"{operation}_{kind}_meta({args});")
                visit(f'{operation} {kind} metadata', 'MISS', *([marker] if value else []),
                      path=directory_path, absent=() if value else ('Edited' + key,))
                visit(f'warm after {operation} {kind} metadata', hit, path=directory_path)
        blocks = {
            'Query Loop': '<!-- wp:query {"query":{"postType":"post","perPage":10,"inherit":false}} --><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --><!-- /wp:query -->',
            'Latest Posts': '<!-- wp:latest-posts {"postsToShow":10} /-->',
        }
        for name, block in blocks.items():
            wp(f"wp_update_post(array('ID'=>{directory}, 'post_content'=>'{block}'));")
            visit(name + ' cold', 'MISS', path=directory_path)
            visit(name + ' warm', hit, path=directory_path)
            entry = int(wp("echo wp_insert_post(array('post_type'=>'post', 'post_status'=>'publish', 'post_title'=>'Dependency fixture'));"))
            try:
                visit(name + ' after publication', 'MISS', 'Dependency fixture', path=directory_path)
                visit(name + ' warm with post', hit, 'Dependency fixture', path=directory_path)
                wp(f"wp_update_post(array('ID'=>{entry}, 'post_title'=>'Revised fixture'));")
                visit(name + ' after title edit', 'MISS', 'Revised fixture', path=directory_path, absent=('Dependency fixture',))
                visit(name + ' warm after edit', hit, 'Revised fixture', path=directory_path)
                wp(f"wp_update_post(array('ID'=>{entry}, 'post_status'=>'draft'));")
                visit(name + ' after withdrawal', 'MISS', path=directory_path, absent=('Revised fixture',))
            finally:
                wp(f"wp_delete_post({entry}, true);")
    finally:
        if mode == 'early':
            wp("orchard_page_cache_sync_early(false);")
        wp(f"require_once ABSPATH.'wp-admin/includes/user.php'; wp_delete_user({int(user)}); "
           f"wp_delete_nav_menu({int(menu)}); wp_delete_post({int(post)}, true); wp_delete_post({int(other)}, true); "
           f"wp_delete_post({int(directory)}, true);")


failures = []
for mode in ('standard', 'early'):
    with tempfile.TemporaryDirectory() as tmp:
        work = Path(tmp)
        (work / 'common.php').write_text(common)
        (work / 'template.php').write_text(template)
        (work / 'index.php').write_text("""<?php
require __DIR__ . '/common.php';
define('WP_USE_THEMES', true);
add_filter('template_include', static function () { return __DIR__.'/template.php'; }, PHP_INT_MAX);
require getenv('ORCHARD_WP') . '/wp-blog-header.php';
""")
        try:
            run_mode(work, mode)
        except AssertionError as error:
            failures.append(str(error))
if failures:
    sys.exit('\n'.join(failures))
