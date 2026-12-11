<?php
// wp eval-file /path/to/tests/wordpress.php on a disposable site with Orchard Object Cache active.
use Orchard\ObjectCache\Cache;
use Orchard\ObjectCache\Store;
use Orchard\ObjectCache\Plugin;

if (!defined('WP_CLI') || !WP_CLI || getenv('ORCHARD_TEST_SITE') !== 'disposable') {
    throw new RuntimeException('Run on a disposable WordPress installation with ORCHARD_TEST_SITE=disposable.');
}
$checks = 0;
$check = static function ($want, $got) use (&$checks) {
    ++$checks;
    if ($want !== $got) {
        throw new RuntimeException('Assertion ' . $checks . ' at line ' . debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line'] . ': expected ' . var_export($want, true) . ' got ' . var_export($got, true));
    }
};
$check(true, wp_using_ext_object_cache());
$check('good', Plugin::site_health()['status']);
// A language pack can translate human-readable metrics and diagnostics while machine keys remain stable.
$translate = static fn($translated, $original) => match ($original) {
    'Redis hits' => 'Accès Redis',
    'Redis connection failed.' => 'Échec de connexion Redis.',
    default => $translated,
};
add_filter('gettext_orchard-object-cache', $translate, 10, 2);
try {
    $check('Accès Redis', Plugin::metric_label('redis_hits'));
    $check('Échec de connexion Redis.', Plugin::error_message('Redis connection failed.'));
} finally {
    remove_filter('gettext_orchard-object-cache', $translate);
}

// Core compares the proposed save to the latest regular revision, including legacy revision names.
$parent = wp_insert_post(['post_type'=>'post', 'post_status'=>'publish', 'post_title'=>'Orchard Object Cache revision test'], true);
$check(false, is_wp_error($parent));
try {
    $regular = _wp_put_post_revision($parent);
    wp_update_post(['ID'=>$regular, 'post_name'=>"legacy-$parent-revision"]);
    for ($i=0; $i<12; ++$i) {
        _wp_put_post_revision($parent, true);
    }
    $history = array_keys(wp_get_post_revisions($parent));
    $check(true, count($history) >= 13);
    $selected = [];
    $observe = static function ($query) use ($parent, &$selected) {
        if ($parent === $query->get('post_parent') && 'revision' === $query->get('post_type') && $query->get('post__in')) {
            $selected = $query->get('post__in');
        }
    };
    add_action('pre_get_posts', $observe, PHP_INT_MAX);
    try {
        wp_save_post_revision($parent);
    } finally {
        remove_action('pre_get_posts', $observe, PHP_INT_MAX);
    }
    $check([], $selected);
    $check($history, array_keys(wp_get_post_revisions($parent)));
    wp_update_post(['ID'=>$parent, 'post_title'=>'Changed title']);
    $check(count($history) + 1, count(wp_get_post_revisions($parent)));
} finally {
    wp_delete_post($parent, true);
}
$config = ['read_connection' => true] + Orchard\ObjectCache\settings();
$prefix = bin2hex(random_bytes(12));
$client = static function ($namespace, $settings = null) use ($config) {
    return new Cache(new Store($settings ?? $config, $namespace), true, 1);
};
$a = $client($prefix);
$b = $client($prefix);
$other = $client($prefix . '-other');
$check('', $a->health());
if (!empty($config['tls'])) {
    if ($host = getenv('ORCHARD_TEST_MISMATCH_HOST')) {
        $mismatch = $config;
        $mismatch['host'] = $host;
        $check(false, $client($prefix, $mismatch)->health() === '');
    }
    $untrusted = $config;
    $untrusted['cafile'] = __FILE__; // A regular file containing no certificates.
    $check(false, $client($prefix, $untrusted)->health() === '');
}
foreach ([null, false, 0, '', ['sku'=>17], (object)['sku'=>17]] as $i => $value) {
    $check(true, $a->set($i, $value));
    $read = $b->get($i, '', true, $found);
    $check(true, $found); $check(serialize($value), serialize($read));
}
$check(true, $a->set('price', '5.5', 'products', 2));
$check(false, $b->add('price', 20, 'products'));
$check(false, $b->replace('absent', 20, 'products'));
$check(7.5, $b->incr('price', 2, 'products'));
$check(0, $a->decr('price', 20, 'products'));
$check(true, $a->set('keep', 'here', 'other'));
$other->set('keep', 'foreign', 'other');
$a->add_global_groups('users');
$a->set('shared',1,'users'); $a->switch_to_blog(2);
$check(1,$a->get('shared','users',true)); $check(false,$a->get('keep','other',true));
$a->set('site',2,'products'); $a->switch_to_blog(1);
$check(true,$a->set_multiple(['sku'=>123,'stock'=>0],'catalog')['sku']);
$check(2,$b->prefetch(['sku','stock','missing'],'catalog'));
$check(0,$b->prefetch(['sku','stock'],'catalog'));
$check(['stock'=>0,'sku'=>123],$b->get_multiple(['stock','sku'],'catalog'));
$check(true,$b->flush_group('catalog'));
$check(false,$a->get('sku','catalog',true));
$check('here',$a->get('keep','other',true));
$a->add_non_persistent_groups('volatile');
$a->set('temporary','x','volatile'); $check(false,$b->get('temporary','volatile',true));
$a->set('nonnumeric',[1]); $check(4,$b->incr('nonnumeric',4));
$check(true,$a->set('n',0));
if (function_exists('pcntl_fork')) {
    // A PHP shutdown in a fork would send TLS close_notify on copies of the
    // parent's live sockets. Replace the child process after its work so each
    // independent worker leaves the parent's connections alone.
    $finish_worker = static function ($code) {
        pcntl_exec(PHP_BINARY, ['-n','-r','exit(' . (int) $code . ');']);
        throw new RuntimeException('Could not finish forked worker');
    };
    $children = [];
    // Store initialization reads recovery markers. Each worker needs its own SQL connection.
    global $wpdb;
    $wpdb->close();
    for ($w = 0; $w < 4; ++$w) {
        $pid = pcntl_fork();
        if ($pid < 0) { throw new RuntimeException('fork failed'); }
        if ($pid === 0) {
            if (!$wpdb->db_connect(false)) { $finish_worker(2); }
            $worker = $client($prefix);
            $won = $worker->add('lock', $w);
            for ($n = 0; $n < 50; ++$n) {
                if ($worker->incr('n') === false) { fwrite(STDERR, 'Counter failed at step ' . $n . '. Health: ' . $worker->health() . PHP_EOL); $finish_worker(2); }
            }
            $finish_worker($won ? 1 : 0);
        }
        $children[] = $pid;
    }
    $check(true, $wpdb->db_connect(false));
    $wins = 0;
    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
        $check(true, pcntl_wifexited($status));
        $code = pcntl_wexitstatus($status);
        $check(true,$code <= 1); $wins += $code;
    }
    $check(1,$wins); $check(200,$a->get('n','',true));
}
$a->set_multiple(['a'=>1,'b'=>2,'c'=>3], 'other-worker',60);
$check(['a'=>1,'b'=>2],$b->get_multiple(['a','b'],'other-worker',true));
$a->flush_group('other-worker');
$a->set_multiple(['a'=>10,'c'=>30], 'other-worker',60);
$check(['a'=>10,'b'=>false,'c'=>30],$b->get_multiple(['a','b','a','c'],'other-worker',true));
$otherNamespace = $prefix . '-flush';
$fullWriter = $client($otherNamespace); $fullReader = $client($otherNamespace);
$fullWriter->set_multiple(['a'=>1,'c'=>3],'other-worker');
$fullReader->get_multiple(['a','c'],'other-worker');
$fullWriter->flush();
$fullWriter->set_multiple(['a'=>8,'c'=>9], 'other-worker',60);
$check(['a'=>8,'c'=>9],$fullReader->get_multiple(['a','c'],'other-worker',true));
$fullWriter->flush();
// Grow a small hash through individual writes and preserve independent expiries.
$a->set_multiple(['short'=>1,'long'=>2],'growth',30);
for ($i=0; $i<135; ++$i) { $a->set($i, $i, 'growth',60); }
$check(1,$b->get('short','growth',true)); $check(134,$b->get(134,'growth',true));
// Cross a wall-clock second while the one-second WordPress TTL is still live.
$ttl_group = 'fractional-expiry';
$values = ['read'=>false, 'add'=>1, 'replace'=>1, 'counter'=>1, 'untouched'=>1];
$next_second = floor(microtime(true)) + 1;
usleep((int)(($next_second + 0.70 - microtime(true)) * 1000000));
$started = microtime(true);
$a->set_multiple($values, $ttl_group, 1);
$a->set('single', false, $ttl_group, 1);
usleep(450000);
$check(false, $a->get('read', $ttl_group, false, $found));
$check(true, $found);
$check(false, $b->get('single', $ttl_group, true, $found));
$check(true, $found);
$check(false, $b->add('add', 2, $ttl_group));
$check(true, $b->replace('replace', 2, $ttl_group, 60));
$check(2, $b->incr('counter', 1, $ttl_group));
usleep((int)max(0, ($started + 1.10 - microtime(true)) * 1000000));
$check(false, $a->get('read', $ttl_group, false, $found));
$check(false, $found);
$check(false, $b->get('counter', $ttl_group, true, $found));
$check(false, $found);
$check(true, $b->add('add', 3, $ttl_group, 60));
$check(false, $b->replace('untouched', 3, $ttl_group));
$check(2, $a->get('replace', $ttl_group, true));

// Time spent encoding counts towards the deadline, including for untouched batch siblings.
class OrchardSlowExpiryFixture {
    public function __serialize(): array { usleep(1100000); return []; }
}
foreach ([3, 130] as $count) {
    $group = 'expired-during-write-' . $count;
    $batch = array_fill(0, $count, 'old');
    $batch['slow'] = new OrchardSlowExpiryFixture();
    $a->set_multiple($batch, $group, 1);
    $check(true, $b->add(0, 'new owner', $group, 60));
    $check(false, $b->replace(1, 'too late', $group));
    $check(false, $b->get(2, $group, true, $found));
    $check(false, $found);
    $check('new owner', $a->get(0, $group, true));
}

// Preserve a shared batch deadline across later writes with different TTLs.
$a->set_multiple(['short'=>2,'sibling'=>3,'fresh'=>4], 'ttl-cohort', 2);
$check(3,$b->incr('short',1,'ttl-cohort'));
$check(3,$b->get('short','ttl-cohort',true));
$a->set('long',7,'ttl-cohort',60);
$check(4,$b->incr('sibling',1,'ttl-cohort'));
$readAheadClient = $client($prefix);
$readAheadClient->get('short','ttl-cohort');
$readAheadClient->get('sibling','ttl-cohort');
sleep(2);
$a->set('fresh',55,'ttl-cohort',60);
$check(55,$readAheadClient->get('fresh','ttl-cohort'));
$check(false,$b->get('short','ttl-cohort',true));
$check(false,$b->get('sibling','ttl-cohort',true));
$check(7,$b->get('long','ttl-cohort',true));

// Create a genuine 1.0 directory/serialized string pair in this disposable
// namespace, then exercise the upgrade and first post-flush write.
$fixture = new Store($config, $prefix);
$fixture->run('get','fixture',['missing']);
$prop = new ReflectionProperty(Store::class, 'redis');
if (PHP_VERSION_ID < 80100) { $prop->setAccessible(true); }
$redis = $prop->getValue($fixture);
$root = 'orchard:v1:' . hash('sha256',$prefix);
// Model a request whose Redis circuit is already open after warming its local cache.
$failed_store = new Store($config, $prefix);
$failed = new Cache($failed_store, true, 1);
$failed->set_multiple(['counter'=>10, 'one'=>1, 'two'=>2], 'outage', 60);
$failed_store->error = 'Redis unavailable in this request.';
$check(false, $failed->incr('counter', 1, 'outage'));
$check(false, $failed->decr('counter', 1, 'outage'));
$check(10, $failed->get('counter', 'outage'));
$check(false, $failed->delete('one', 'outage'));
$check(['two'=>false], $failed->delete_multiple(['two'], 'outage'));
$check(false, $failed->get('two', 'outage'));
$fresh = $client($prefix);
$check(['counter'=>false, 'one'=>false, 'two'=>false], $fresh->get_multiple(['counter','one','two'], 'outage', true));
$check('foreign', $other->get('keep', 'other', true));
foreach (['set', 'set_multiple', 'flush_group', 'flush'] as $op) {
    $fresh->set('retry', 'old', 'outage');
    if ($op === 'set') { $failed->set('retry', 'dirty', 'outage'); }
    elseif ($op === 'set_multiple') { $failed->set_multiple(['retry'=>'dirty'], 'outage'); }
    elseif ($op === 'flush_group') { $failed->flush_group('outage'); }
    else { $failed->flush(); }
    $fresh = $client($prefix);
    $check(false, $fresh->get('retry', 'outage', true));
}
$failed->add_non_persistent_groups(['runtime-only']);
$failed->set('counter', 10, 'runtime-only');
$check(11, $failed->incr('counter', 1, 'runtime-only'));
$check(true, $failed->delete('counter', 'runtime-only'));

// PHP's configurable float serialization must not round the embedded deadline.
$old_precision = ini_set('serialize_precision', '6');
try {
    $before = microtime(true);
    $a->set('flag', false, 'deadline-precision', 60);
    [$raw] = $fixture->run('get', 'b1:deadline-precision', ['flag']);
    $until = unserialize($raw)[1];
    $check(true, $until >= $before + 59.999 && $until <= microtime(true) + 60.001);
    $check(false, $b->get('flag', 'deadline-precision', true, $found));
    $check(true, $found);
} finally {
    ini_set('serialize_precision', $old_precision);
}

// The Redis key is live while its embedded deadline has already passed.
$expired_scope = 'b1:expired-wire';
$fixture->run('set', $expired_scope, [60, 'first', serialize([10, time()-1]), 'second', serialize([20, time()-1])]);
$check(false, $a->get('first', 'expired-wire', true, $found)); $check(false, $found);
$check(['first'=>false, 'second'=>false], $a->get_multiple(['first','second'], 'expired-wire', true));
$check(false, $a->incr('first', 1, 'expired-wire'));
$check(false, $b->decr('second', 1, 'expired-wire'));

// A trusted object's old serialized representation can become unreadable after an upgrade.
class OrchardLegacyCacheFixture {
    public static $repair;
    public function __wakeup(): void {
        if (self::$repair) { (self::$repair)(); }
        throw new UnexpectedValueException('Old object schema');
    }
}
$a->set('legacy', new OrchardLegacyCacheFixture(), 'object-schema');
$check(false, $b->get('legacy', 'object-schema', true, $found)); $check(false, $found);
$a->set('bulk', new OrchardLegacyCacheFixture(), 'object-schema');
$check(['bulk'=>false], $b->get_multiple(['bulk'], 'object-schema', true));
$check(['legacy'=>true, 'bulk'=>true], $b->add_multiple(['legacy'=>'rebuilt','bulk'=>'rebuilt'], 'object-schema'));
$check([0], $fixture->run('discard', 'b1:object-schema', ['legacy', serialize([new OrchardLegacyCacheFixture(),0])]));
// A different writer repairs the entry between reading its bytes and discarding them.
$a->set('raced', new OrchardLegacyCacheFixture(), 'object-schema');
OrchardLegacyCacheFixture::$repair = static function () use ($a) {
    $a->set('raced', 'repaired by another worker', 'object-schema');
};
$check(false, $b->get('raced', 'object-schema', true, $found)); $check(false, $found);
OrchardLegacyCacheFixture::$repair = null;
$check('repaired by another worker', $b->get('raced', 'object-schema', true));
$redis_clock = (int)$redis->time()[0];
$counter_wire = serialize([4,$redis_clock]);
$fixture->run('set','b1:counter-deadline',[60,'n',$counter_wire]);
$check([-1], $fixture->run('cas','b1:counter-deadline',['n',$counter_wire,serialize([5,$redis_clock]),$redis_clock]));
$check([$counter_wire],$fixture->run('get','b1:counter-deadline',['n']));
$check('rebuilt', $a->get('legacy', 'object-schema', true));

// Upgrade a large Redis 6-style cohort without copying its existing payload.
$legacy_id = bin2hex(random_bytes(16));
$legacy_hash = $root . ':!' . $legacy_id;
$old_deadline = time()+60;
$redis->hSet($root, 'b1:big-cohort', '!'.$legacy_id);
$redis->hMSet($legacy_hash, [
    'big'=>serialize([str_repeat('x', 300000), $old_deadline]),
    'counter'=>serialize([4, $old_deadline]), 'short'=>serialize(['old', $old_deadline]),
]);
$redis->expire($legacy_hash, 60);
$redis->setEx($root.':'.$legacy_id.':big', 60, serialize(['stale',0]));
$redis->setEx($root.':'.$legacy_id.':deleted', 60, serialize(['deleted',0]));
$check(true, $b->set('fresh', 'new', 'big-cohort', 30));
$mixed_token = $redis->hGet($root, 'b1:big-cohort');
$check(1, preg_match('/^\+!'.$legacy_id.':([a-f0-9]{32})$/D', $mixed_token, $matches));
$new_id = $matches[1];
$check(false, $new_id === $legacy_id);
$check(false, $b->get('deleted', 'big-cohort', true));
$check(0, $redis->exists($root.':'.$new_id.':big'));
$check(false, $b->add('counter', 9, 'big-cohort'));
$check(5, $a->incr('counter', 1, 'big-cohort'));
$check(['counter'=>5,'fresh'=>'new'], $b->get_multiple(['counter','fresh'], 'big-cohort', true));
$check(['counter'=>5,'fresh'=>'new'], $b->get_multiple(['counter','fresh'], 'big-cohort', true));
$check(true, $a->replace('short', 'replacement', 'big-cohort', 1));
$check(false, $redis->hExists($legacy_hash, 'short'));
$check(true, $a->delete('counter', 'big-cohort'));
$check(300000, strlen($b->get('big', 'big-cohort', true)));
$check(true, $b->flush_group('big-cohort'));
$check(true, $b->sweep_pending());
$check(0, $redis->exists($legacy_hash, $root.':'.$new_id.':fresh'));
$redis->hSet($root, 'b1:old-mixed', '+'.$legacy_id);
$redis->hSet($legacy_hash, 'big', serialize(['authoritative',0]));
$redis->expire($legacy_hash,60);
$check('authoritative',$a->get('big','old-mixed',true));
$check(false,$a->get('deleted','old-mixed',true));
$check(true,$a->add('deleted','rebuilt','old-mixed'));
$check('rebuilt',$b->get('deleted','old-mixed',true));


$token = bin2hex(random_bytes(16));
$redis->hSet($root,'b1:upgrade',$token);
$redis->setex($root . ':' . $token . ':existing',60,serialize(['before',0]));
$check('before',$b->get('existing','upgrade',true));
$check(true,$b->replace('existing','after','upgrade',45));
$check(['existing'=>'after','absent'=>false],$a->get_multiple(['existing','absent'],'upgrade',true));
$check($token,$redis->hGet($root,'b1:upgrade'));
$b->flush_group('upgrade'); $check(true, $b->sweep_pending()); $a->set('existing','new','upgrade');
$check('new',$b->get('existing','upgrade',true));
$check(0, $redis->exists($root . ':' . $token . ':existing'));
$check(false,$token === $redis->hGet($root,'b1:upgrade'));
$check(false,$b->get('price','products',true));
$check(true,$a->flush());
$check(false,$b->get('keep','other',true));
$check('foreign',$other->get('keep','other',true)); $other->flush();
$a->record(); $check(1,$b->hourly()['requests']);
$keys = ['01', 1, "binary\0key", '0e1'];
$values = array_combine($keys, [false, null, 'binary', 'exponent']);
$a->set_multiple($values, 'field-names', 30);
$check($values, $b->get_multiple($keys, 'field-names', true));
$check($values, $b->get_multiple($keys, 'field-names', true));
$a->set_multiple(array_fill(0, 130, 'large'), 'many-fields', 30);
$bounded = $client($prefix);
$bounded->get(0,'many-fields'); $bounded->get(1,'many-fields'); $bounded->get(2,'many-fields');
$check(1,$bounded->metrics()['read_ahead_hits']);
// Finish prior queued jobs so this fixture can drive one named cleanup by hand.
$check(true, $a->sweep_pending());
// Arrange a flush with a second worker writing after invalidation and between scan pages.
$orphan = bin2hex(random_bytes(16));
$oldKeys = [$root.':sample:'.$orphan, $root.':~'.$orphan, $root.':!'.$orphan];
for ($i=0; $i<512; ++$i) { $oldKeys[] = $root.':'.$orphan.':old:'.$i; }
foreach ($oldKeys as $oldKey) { $redis->setex($oldKey, 60, 'retired'); }
$history = $root.':hour:2026010100';
$unknown = $root.':future-format';
$redis->hSet($history, 'requests', 1); $redis->setex($unknown, 60, 'keep');
$job = bin2hex(random_bytes(16)); $passes = 0;
$fixture->run('flush','',[$job]);
foreach (['collect', 'protect', 'sweep'] as $phase) {
    $cursor = '0';
    do {
        $b->set('page-'.$passes, 'current', 'concurrent', 60);
        $page = $fixture->run($phase, '', [$cursor, $job]);
        $check(true, is_array($page));
        [$cursor] = $page;
        ++$passes;
    } while ((string)$cursor !== '0');
}
$check(true, $passes > 1);
$check(0, $redis->exists(...$oldKeys));
for ($i=0; $i<$passes; ++$i) { $check('current', $a->get('page-'.$i, 'concurrent', true)); }
$check('1',$redis->hGet($history,'requests')); $check('keep',$redis->get($unknown));
// A full flush also collects old storage if a previous flush already removed the directory.
$fixture->run('flush');
$redis->setex($oldKeys[0], 60, 'retired');
$check(true, $a->flush()); $check(1, $redis->exists($oldKeys[0]));
$check(true, $a->sweep_pending()); $check(0, $redis->exists($oldKeys[0]));
foreach ($oldKeys as $oldKey) { $redis->setex($oldKey, 60, 'retired'); }
$check(true, $a->flush());
$pending_key = $root . ':pending-sweeps';
$check(1, $redis->lLen($pending_key));
$batches = 0;
do {
    $b->set('active-' . $batches, 'current', 'resumable', 60);
    $finished = $client($prefix)->sweep_pending(0.0);
    ++$batches;
    if (1 === $batches) {
        $check(false, $finished);
        $check(1, $redis->lLen($pending_key));
        $check(1, $redis->hLen($root . ':sweep-progress'));
    }
} while (false === $finished && $batches < 100000);
$check(true, $finished);
$check(0, $redis->exists(...$oldKeys));
$check(0, $redis->lLen($pending_key));
$check(0, $redis->exists($root . ':sweep-progress'));
for ($i = 0; $i < $batches; ++$i) { $check('current', $a->get('active-' . $i, 'resumable', true)); }
foreach ($oldKeys as $oldKey) { $redis->setex($oldKey, 60, 'retired'); }
$check(true, $a->flush());
$check(true, $a->flush());
$check(1, $redis->lLen($pending_key));
$oldest = $redis->lIndex($pending_key, 0);
$redis->unlink($root . ':cleanup:' . explode('|', $oldest, 2)[1]);
$b->set('after-expiry', 'current', 'resumable', 60);
$check(true, $client($prefix)->sweep_pending());
$check(0, $redis->exists(...$oldKeys));
$check(0, $redis->lLen($pending_key));
$check('current', $a->get('after-expiry', 'resumable', true));
$check(true, $a->flush());
$late_entry = $redis->lIndex($pending_key, 0);
$late_scratch = $root . ':cleanup:' . explode('|', $late_entry, 2)[1];
$advancing = $client($prefix);
do {
    $check(false, $advancing->sweep_pending(0.0) === null);
} while ($redis->lLen($pending_key) && (int) $redis->hGet($root . ':sweep-progress', $late_entry) < 2);
$candidates = $redis->hLen($late_scratch);
$late_store = new Store($config, $prefix);
$late_worker = new Cache($late_store, true, 1);
$late_worker->get('warm-up', 'resumable', true);
$check(true, \Closure::bind(fn() => $this->sweep_page($late_entry, ''), $late_store, $late_store)());
$check($candidates, $redis->hLen($late_scratch));
$check(true, $client($prefix)->sweep_pending());
$check(0, $redis->lLen($pending_key));
$handoff_store = new Store($config, $prefix);
$handoff_cache = new Cache($handoff_store, true, 1);
$handoff_cache->set('grouped', 'value', 'handoff', 60);
$handoff_job = bin2hex(random_bytes(16));
$check(false, null === $handoff_store->run('flush', '', [$handoff_job]));
$check(['|' . $handoff_job], $redis->lRange($pending_key, 0, -1));
$handoff_cache->set_multiple(array_fill(0, 130, 'large'), 'handoff', 60);
$handoff_cache->set('grouped', 'value', 'handoff', 60);
$handoff_scope = \Closure::bind(fn() => $this->scope('handoff'), $handoff_cache, $handoff_cache)();
$retired_group = $handoff_store->run('flush_group', $handoff_scope)[0];
$check(true, is_string($retired_group));
$check(['|' . $handoff_job, $retired_group . '|'], $redis->lRange($pending_key, 0, -1));
$check(true, $client($prefix)->sweep_pending());
$check(0, $redis->lLen($pending_key));
$redis->unlink($history,$unknown);

// Exercise two independent workers after the secondary socket is warm.
$large = array_fill(0, 600, 'seed');
$a->set_multiple($large, 'scattered',60);
for ($i=0;$i<16;++$i) {
    $check('seed', $b->get($i,'scattered',true));
    $check(true, $b->set($i,"changed\0".$i,'scattered',60));
    $check("changed\0".$i,$a->get($i,'scattered',true));
}
$a->flush_group('scattered');
$check(false,$b->get(0,'scattered',true));
$a->set_multiple($large, 'scattered',60); $b->get(0,'scattered',true);
$staleGen = $redis->hGet($root, 'b1:scattered');
$check(true, $a->flush_group('scattered'));
$check(true, $a->sweep_pending());
$check(0,$redis->exists($root.':'.$staleGen.':0', $root.':sample:'.$staleGen));
$check(true,$b->set(55,'after group flush','scattered',2));
$check('after group flush',$a->get(55,'scattered',true));
$check(0, $redis->exists($root.':'.$staleGen.':55'));
$a->flush(); $a->set_multiple($large,'scattered',60);
$check(true,$b->set(55,'after namespace flush','scattered',2));
$check('after namespace flush',$a->get(55,'scattered',true));
sleep(2); $check(false,$a->get(55,'scattered',true));
$off = $client($prefix, ['read_ahead' => false] + $config);
$off->get('01','field-names'); $off->get(1,'field-names'); $off->get('0e1','field-names');
$check(0,$off->metrics()['read_ahead_hits']);
$a->flush();
// Core writes translation directory listings one at a time during bootstrap.
$a->add_global_groups('translation_files');
$a->set('plugins', ['plugin.mo'], 'translation_files', 60);
$a->set('themes', ['theme.mo'], 'translation_files', 60);
$a->set('core', [], 'translation_files', 60);
$directories = $client($prefix);
$directories->add_global_groups('translation_files');
$check(['plugin.mo'], $directories->get('plugins', 'translation_files'));
$check(['theme.mo'], $directories->get('themes', 'translation_files'));
$check([], $directories->get('core', 'translation_files'));
$check(1, $directories->metrics()['redis_calls']);
$check(2, $directories->metrics()['read_ahead_hits']);
$a->delete('themes', 'translation_files');
$check(false, $directories->get('themes', 'translation_files', true));
$off->add_global_groups('translation_files');
$check(['plugin.mo'], $off->get('plugins', 'translation_files'));
$check([], $off->get('core', 'translation_files'));
$check(0, $off->metrics()['read_ahead_hits']);
$a->flush();
// Two ordinary reads prefetch the remaining entries into this request.
$group = 'forced-read-ahead';
$seed = ['first'=>1, 'second'=>2, 'flag'=>false, 'neighbor'=>'old', 'added'=>4, 'replaced'=>5, 'counter'=>6];
$warm = static function () use ($client, $prefix, $config, $group) {
    $reader = $client($prefix, ['timeout'=>0.1] + $config);
    $reader->get('first', $group);
    $reader->get('second', $group);
    return $reader;
};
$a->set_multiple($seed, $group, 60);
$single = $warm();
$bulk = $warm();
$a->delete('flag', $group);
$a->set('neighbor', 'new', $group, 60);
$check(false, $single->get('flag', $group, true, $found));
$check(false, $found);
$check(false, $single->get('flag', $group, false, $found));
$check(false, $found);
$check(['flag'=>false, 'neighbor'=>'new'], $bulk->get_multiple(['flag','neighbor'], $group, true));
$check(false, $bulk->get('flag', $group, false, $found));
$check(false, $found);

// A confirmed Redis response supersedes any prefetched version.
$a->set('added', 40, $group);
$a->delete('replaced', $group);
$check(false, $single->add('added', 41, $group));
$check(40, $single->get('added', $group));
$check(false, $single->replace('replaced', 51, $group));
$check(false, $single->get('replaced', $group, false, $found));
$check(false, $found);
$check(7, $single->incr('counter', 1, $group));
$check(7, $single->get('counter', $group));

// CLIENT PAUSE affects the entire server. Opt in only on a dedicated test Redis.
if (getenv('ORCHARD_TEST_PAUSE_REDIS') === '1') {
    $a->flush_group($group);
    $a->set_multiple($seed, $group, 60);
    $single = $warm();
    $bulk = $warm();
    $expiry_group = 'prefetched-expiry';
    $a->set_multiple(['first'=>1, 'second'=>2, 'expires'=>3], $expiry_group, 1);
    $single->get('first', $expiry_group);
    $single->get('second', $expiry_group);
    $redis->rawCommand('CLIENT', 'PAUSE', 1500);
    try {
        $check(false, $single->get('flag', $group, true, $found));
        $check(true, $found);
        $check('old', $single->get('neighbor', $group, true));
        $check(['flag'=>false, 'neighbor'=>'old', 'missing'=>false], $bulk->get_multiple(['flag','neighbor','missing'], $group, true));
        $check(false, $bulk->get('flag', $group, false, $found));
        $check(true, $found);
        $check(false, $bulk->get('missing', $group, false, $found));
        $check(false, $found);
        $check(false, $bulk->add('lock', 1, $group));
        $check(false, $single->add('added', 40, $group));
        $check(false, $single->replace('replaced', 50, $group));
        $check(false, $single->incr('counter', 1, $group));
        $check(['added'=>4, 'replaced'=>5, 'counter'=>6], $single->get_multiple(['added','replaced','counter'], $group));
    } finally {
        usleep(1500000);
    }
    $single->delete('neighbor', $group);
    $check(false, $client($prefix)->get('neighbor', $group, true));
    $check(false, $single->get('expires', $expiry_group, true, $found));
    $check(false, $found);
    $check(true, $single->flush_runtime());
    $check(false, $single->get('flag', $group, true, $found));
    $check(false, $found);
}
// Close only this reader's optional transport, leaving its PhpRedis connection healthy.
$group = 'single-read-connection';
$a->set_multiple(array_fill(0, 600, 'seed'), $group, 60);
$store = new Store($config, $prefix);
$reader = new Cache($store, true, 1);
for ($i=0; $i<10; ++$i) {
    $check('seed', $reader->get($i, $group, true));
}
$socket = (function () { return $this->socket; })->call($store);
$stream = (function () { return $this->stream; })->call($socket);
$check(true, stream_socket_shutdown($stream, STREAM_SHUT_RDWR));
$a->flush_group($group);
$a->set(0, 'new generation', $group, 60);
$check('new generation', $reader->get(0, $group, true, $found));
$check(true, $found);
$check(false, $reader->get(1, $group, true, $found));
$check(false, $found);
$check(true, $reader->add('lock', 1, $group, 60));
$check(false, $a->add('lock', 2, $group, 60));
$check(1, $a->get('lock', $group, true));
if (!Orchard\ObjectCache\uses_custom_prefix(Orchard\ObjectCache\settings())) {
    $bootstrap_queries = 0;
    $count_bootstrap = static function ($sql) use (&$bootstrap_queries) {
        if (strpos($sql, 'orchard_object_cache_recovery_auto') !== false || strpos($sql, "'siteurl'") !== false) {
            ++$bootstrap_queries;
        }
        return $sql;
    };
    add_filter('query', $count_bootstrap);
    try {
        $booted = new Cache(Orchard\ObjectCache\make_store(), true, 1);
        $booted->get('anything', 'bootstrap-queries', true);
    } finally {
        remove_filter('query', $count_bootstrap);
    }
    $check(1, $bootstrap_queries);
    $check('', $booted->health());
}
global $wpdb;
$auto_marker = 'orchard_object_cache_recovery_auto';
$auto_marker_value = static function () use ($wpdb, $auto_marker) {
    return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->base_prefix}options WHERE option_name = %s", $auto_marker));
};
$wpdb->delete($wpdb->base_prefix . 'options', ['option_name' => $auto_marker]);
$wpdb->delete($wpdb->base_prefix . 'options', ['option_name' => $auto_marker . '_claim']);
$auto_writer = new Cache(Orchard\ObjectCache\make_store(), true, 1);
$auto_writer->set('price', 'old', 'bootstrap-race', 600);
$check('old', $auto_writer->get('price', 'bootstrap-race', true));
$late_reader = new Cache(Orchard\ObjectCache\make_store(), true, 1);
$wpdb->replace($wpdb->base_prefix . 'options', ['option_name' => $auto_marker, 'option_value' => bin2hex(random_bytes(16)), 'autoload' => 'no']);
$check(false, $late_reader->get('price', 'bootstrap-race', true));
$check(null, $auto_marker_value());
$auto_writer->set('price', 'old', 'bootstrap-race', 600);
$identified_store = Orchard\ObjectCache\make_store();
$check(true, '' !== $identified_store->target_id());
$wpdb->replace($wpdb->base_prefix . 'options', ['option_name' => $auto_marker, 'option_value' => bin2hex(random_bytes(16)), 'autoload' => 'no']);
$check(false, (new Cache($identified_store, true, 1))->get('price', 'bootstrap-race', true));
$check(null, $auto_marker_value());
$identity_lookups = 0;
$counted_identity = static function () use (&$identity_lookups) {
    ++$identity_lookups;
    return Orchard\ObjectCache\automatic_identity();
};
$rejected = new Cache(new Store(['password' => 'not-the-configured-password'] + $config, $counted_identity, true), true, 1);
$check(false, $rejected->get('price', 'bootstrap-race', true));
$check(0, $identity_lookups);
$accepted = new Cache(new Store($config, $counted_identity, true), true, 1);
$check(0, $identity_lookups);
$accepted->get('price', 'bootstrap-race', true);
$check(1, $identity_lookups);
$auto_writer->set('price', 'old', 'bootstrap-race', 600);
$wpdb->replace($wpdb->base_prefix . 'options', ['option_name' => $auto_marker . '_claim', 'option_value' => bin2hex(random_bytes(16)), 'autoload' => 'no']);
$check(false, (new Cache(Orchard\ObjectCache\make_store(), true, 1))->get('price', 'bootstrap-race', true));
$check(null, $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->base_prefix}options WHERE option_name = %s", $auto_marker . '_claim')));
$check(null, $auto_marker_value());
$signed_automatic = static function () use ($config) {
    return new Cache(new Store(['signing_key' => 'fixture-signing-key'] + $config, static function () {
        return Orchard\ObjectCache\automatic_identity();
    }, true), true, 1);
};
$signed_automatic()->set('first', 'written before any read', 'bootstrap-signed', 600);
$check('written before any read', $signed_automatic()->get('first', 'bootstrap-signed', true));
$signing_store = new Store(['signing_key' => 'fixture-signing-key'] + $config, static fn() => Orchard\ObjectCache\automatic_identity(), true);
$signing_store->signature('bootstrap-signed', 'first', 'payload');
$wpdb->replace($wpdb->base_prefix . 'options', ['option_name' => $auto_marker . '_claim', 'option_value' => bin2hex(random_bytes(16)), 'autoload' => 'no']);
$check(false, (new Cache($signing_store, true, 1))->get('first', 'bootstrap-signed', true));
global $wpdb;
$recovered_prefix = $prefix . '-recovered';
$recovered_root = 'orchard:v1:' . hash('sha256', $recovered_prefix);
$recovered_marker = 'orchard_object_cache_recovery_' . hash('sha256', $recovered_prefix);
$retired_key = $recovered_root . ':' . bin2hex(random_bytes(16)) . ':left-behind';
$redis->setex($retired_key, 600, 'stale');
$wpdb->replace($wpdb->base_prefix . 'options', ['option_name' => $recovered_marker, 'option_value' => bin2hex(random_bytes(16)), 'autoload' => 'no']);
$recovering_client = $client($recovered_prefix);
$check(false, $recovering_client->get('anything', 'recovered', true));
$check(1, $redis->lLen($recovered_root . ':pending-sweeps'));
$check(1, $redis->exists($retired_key));
$check(true, $recovering_client->sweep_pending());
$check(0, $redis->exists($retired_key));
$check(0, $redis->lLen($recovered_root . ':pending-sweeps'));
$redis->setex($recovered_root . ':pending-sweeps', 60, 'invalid list');
$check(null, $client($recovered_prefix)->sweep_pending());
$redis->unlink($recovered_root . ':pending-sweeps');

$interrupted_key = $recovered_root . ':' . bin2hex(random_bytes(16)) . ':left-behind';
$redis->setex($interrupted_key, 600, 'stale');
$interrupted_token = bin2hex(random_bytes(16));
$wpdb->replace($wpdb->base_prefix . 'options', ['option_name' => $recovered_marker, 'option_value' => $interrupted_token, 'autoload' => 'no']);
$handoff = new ReflectionMethod(Store::class, 'invalidate_and_queue_cleanup');
if (PHP_VERSION_ID < 80100) { $handoff->setAccessible(true); }
$check(1, $handoff->invoke(new Store($config, $recovered_prefix), $redis, [$recovered_root . ':recovered:v2:' . $interrupted_token]));
$check(1, $redis->lLen($recovered_root . ':pending-sweeps'));
$retry_client = $client($recovered_prefix);
$check(false, $retry_client->get('anything', 'recovered', true));
$check(null, $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->base_prefix}options WHERE option_name = %s", $recovered_marker)));
$check(1, $redis->lLen($recovered_root . ':pending-sweeps'));
$check(true, $retry_client->sweep_pending());
$check(0, $redis->exists($interrupted_key));
$recovered_row = static function (string $name) use ($wpdb) {
    return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->base_prefix}options WHERE option_name = %s", $name));
};
$concurrent_key = $recovered_root . ':' . bin2hex(random_bytes(16)) . ':left-behind';
$redis->setex($concurrent_key, 600, 'stale');
$concurrent_token = bin2hex(random_bytes(16));
foreach ([$recovered_marker, $recovered_marker . '_claim'] as $row) {
    $wpdb->replace($wpdb->base_prefix . 'options', ['option_name' => $row, 'option_value' => $concurrent_token, 'autoload' => 'no']);
}
$second_recovered = false;
$second_recovery = static function ($sql) use (&$second_recovered, $recovered_marker, $retry_client, $client, $recovered_prefix) {
    if (!$second_recovered && stripos(ltrim($sql), 'DELETE') === 0 && strpos($sql, "'" . $recovered_marker . "_claim'") !== false) {
        $second_recovered = true;
        $client($recovered_prefix)->get('anything', 'recovered', true);
        $retry_client->set('lock', 'held by a new owner', 'recovered', 600);
    }
    return $sql;
};
add_filter('query', $second_recovery);
try {
    $client($recovered_prefix)->get('anything', 'recovered', true);
} finally {
    remove_filter('query', $second_recovery);
}
$check(true, $second_recovered);
$check(1, $redis->lLen($recovered_root . ':pending-sweeps'));
$check(null, $recovered_row($recovered_marker));
$check(null, $recovered_row($recovered_marker . '_claim'));
$check('held by a new owner', $client($recovered_prefix)->get('lock', 'recovered', true));
$check(true, $retry_client->sweep_pending());
$check(0, $redis->exists($concurrent_key));
$check('held by a new owner', $client($recovered_prefix)->get('lock', 'recovered', true));

$sweep_logger = new class {
    public $lines = [];
    public function info($message) { $this->lines[] = ['info', $message]; }
    public function success($message) { $this->lines[] = ['success', $message]; }
    public function warning($message) { $this->lines[] = ['warning', $message]; }
    public function error($message) { $this->lines[] = ['error', $message]; }
    public function error_multi_line($lines) {}
    public function debug($message, $group = false) {}
};
$previous_logger = WP_CLI::get_logger();
WP_CLI::set_logger($sweep_logger);
try {
    Plugin::report_sweep(false);
} finally {
    WP_CLI::set_logger($previous_logger);
}
$check([], array_filter($sweep_logger->lines, static function ($line) { return 'success' === $line[0]; }));
$check('warning', $sweep_logger->lines[0][0] ?? '');

$forgotten_root = 'orchard:v1:' . hash('sha256', $prefix . '-forgotten');
$redis->setex($forgotten_root . ':' . bin2hex(random_bytes(16)) . ':old', 600, 'old');
$redis->hSet($forgotten_root, 'b1:old', bin2hex(random_bytes(16)));
$current_store = new Store($config, static fn() => [$prefix, null, null], true);
$check(false, $current_store->remove_other_namespace('orchard:v1:' . hash('sha256', $prefix)));
$check(false, $current_store->remove_other_namespace('not-a-namespace'));
$check(true, $current_store->remove_other_namespace($forgotten_root));
$check(0, $redis->exists($forgotten_root));
$check([], $redis->keys($forgotten_root . ':*'));
$redis->setex($forgotten_root . ':fixture', 60, 'old');
$lazy_old_store = new Store($config, static fn() => [$prefix . '-forgotten', null, null], true);
$redis->hSet($forgotten_root, 'b1:old', bin2hex(random_bytes(16)));
$check(true, $lazy_old_store->retire_namespace());
$check(0, $redis->exists($forgotten_root));
$check(1, $redis->exists($forgotten_root . ':fixture'));
$check(true, $lazy_old_store->remove_namespace());
$check(0, $redis->exists($forgotten_root . ':fixture'));
$outage_prefix = $prefix . '-outage';
$marker = 'orchard_object_cache_recovery_' . hash('sha256', $outage_prefix);
$claim_marker = $marker . '_claim';
$option_value = static function (string $name) use ($wpdb) {
    return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->base_prefix}options WHERE option_name = %s", $name));
};
$marker_value = static function () use ($option_value, $claim_marker) {
    return $option_value($claim_marker);
};
$delete_markers = static function (string $legacy_name) use ($wpdb) {
    $wpdb->delete($wpdb->base_prefix . 'options', ['option_name' => $legacy_name]);
    $wpdb->delete($wpdb->base_prefix . 'options', ['option_name' => $legacy_name . '_claim']);
};
$marker_writes = 0;
$marker_reads = 0;
$count_marker = static function ($sql) use (&$marker_writes, &$marker_reads, $marker) {
    if (strpos($sql, $marker) !== false) {
        if (stripos(ltrim($sql), 'REPLACE') === 0) { ++$marker_writes; }
        if (stripos(ltrim($sql), 'SELECT') === 0) { ++$marker_reads; }
    }
    return $sql;
};
$offline_config = ['host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.1, 'tls' => false] + $config;
$delete_markers($marker);
add_filter('query', $count_marker);
try {
    $first = new Cache(new Store($offline_config, $outage_prefix), true, 1);
    $second = new Cache(new Store($offline_config, $outage_prefix), true, 1);
    for ($i = 0; $i < 50; ++$i) {
        $first->set("key$i", $i, 'outage');
        $second->delete("gone$i", 'outage');
    }
    $check(1, $marker_writes);
    $check(100, $marker_reads);
    $first->set_multiple(array_fill(0, 1000, 'fallback'), 'outage');
    $check(101, $marker_reads);
    $check('fallback', $first->get(999, 'outage'));
    $first->delete_multiple(range(0, 999), 'outage');
    $check(102, $marker_reads);
    $check(false, $first->get(999, 'outage'));
    $check($option_value($marker), $marker_value());
    $check(true, is_string($option_value($marker)));
    $delete_markers($marker);
    $second->set('after-recovery', 1, 'outage');
    $check(2, $marker_writes);
    $check(true, is_string($marker_value()));
    $wpdb->update($wpdb->base_prefix . 'options', ['option_value' => $marker_value() . ':recovering'], ['option_name' => $claim_marker]);
    $first->delete('after-claim', 'outage');
    $check(3, $marker_writes);
    $check(false, strpos((string) $marker_value(), ':recovering'));
    $wpdb->delete($wpdb->base_prefix . 'options', ['option_name' => $claim_marker]);
    $wpdb->replace($wpdb->base_prefix . 'options', ['option_name' => $marker, 'option_value' => bin2hex(random_bytes(16)), 'autoload' => 'no']);
    $first->delete('after-legacy-marker', 'outage');
    $check(5, $marker_writes);
} finally {
    remove_filter('query', $count_marker);
    $delete_markers($marker);
}

$race_prefix = $prefix . '-race';
$race_marker = 'orchard_object_cache_recovery_' . hash('sha256', $race_prefix);
$delete_markers($race_marker);
$worker = $client($race_prefix);
$worker->get('warm-up', 'race', true);
$failing = new Cache(new Store($offline_config, $race_prefix), true, 1);
$failing->delete('setup', 'race');
$check(true, is_string($wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->base_prefix}options WHERE option_name = %s", $race_marker))));
$paused = false;
$pause = static function ($sql) use (&$paused, $race_marker, $worker, $failing) {
    if (!$paused && stripos(ltrim($sql), 'DELETE') === 0 && strpos($sql, $race_marker) !== false) {
        $paused = true;
        $worker->set('price', 'old', 'race');
        $failing->delete('price', 'race');
    }
    return $sql;
};
add_filter('query', $pause);
try {
    $recovering = $client($race_prefix);
    $recovering->get('anything', 'race', true);
} finally {
    remove_filter('query', $pause);
}
$check(true, $paused);
$check(false, $client($race_prefix)->get('price', 'race', true));
$delete_markers($race_marker);

$double_prefix = $prefix . '-double';
$double_marker = 'orchard_object_cache_recovery_' . hash('sha256', $double_prefix);
$delete_markers($double_marker);
$lock_holder = $client($double_prefix);
$lock_holder->get('warm-up', 'double', true);
(new Cache(new Store($offline_config, $double_prefix), true, 1))->delete('price', 'double');
$between_retirements = false;
$second_worker = static function ($sql) use (&$between_retirements, $double_marker, $lock_holder, $client, $double_prefix) {
    if (!$between_retirements && stripos(ltrim($sql), 'DELETE') === 0 && strpos($sql, "'" . $double_marker . "'") !== false) {
        $between_retirements = true;
        $lock_holder->set('lock', 'held by a new owner', 'double', 600);
        $client($double_prefix)->get('anything', 'double', true);
    }
    return $sql;
};
add_filter('query', $second_worker);
try {
    $client($double_prefix)->get('anything', 'double', true);
} finally {
    remove_filter('query', $second_worker);
}
$check(true, $between_retirements);
$check('held by a new owner', $client($double_prefix)->get('lock', 'double', true));
$check(null, $option_value($double_marker));
$check(null, $option_value($double_marker . '_claim'));
$delete_markers($double_marker);

$mixed_prefix = $prefix . '-mixed';
$mixed_marker = 'orchard_object_cache_recovery_' . hash('sha256', $mixed_prefix);
$delete_markers($mixed_marker);
$mixed_writer = $client($mixed_prefix);
$mixed_writer->get('warm-up', 'mixed', true);
(new Cache(new Store($offline_config, $mixed_prefix), true, 1))->delete('hours', 'mixed');
$old_worker_failed = false;
$fresh_legacy_write = static function ($sql) use (&$old_worker_failed, $mixed_marker, $mixed_writer, $client, $mixed_prefix, $wpdb) {
    if (!$old_worker_failed && stripos(ltrim($sql), 'DELETE') === 0 && strpos($sql, "'" . $mixed_marker . "_claim'") !== false) {
        $old_worker_failed = true;
        $mixed_writer->set('hours', 'stale after a failed 1.3.16 delete', 'mixed', 600);
        $wpdb->replace($wpdb->base_prefix . 'options', ['option_name' => $mixed_marker, 'option_value' => bin2hex(random_bytes(16)), 'autoload' => 'no']);
        $client($mixed_prefix)->get('anything', 'mixed', true);
    }
    return $sql;
};
add_filter('query', $fresh_legacy_write);
try {
    $client($mixed_prefix)->get('anything', 'mixed', true);
} finally {
    remove_filter('query', $fresh_legacy_write);
}
$check(true, $old_worker_failed);
$check(false, $client($mixed_prefix)->get('hours', 'mixed', true));
$delete_markers($mixed_marker);

$split_prefix = $prefix . '-split';
$split_marker = 'orchard_object_cache_recovery_' . hash('sha256', $split_prefix);
$delete_markers($split_marker);
$split_holder = $client($split_prefix);
$split_holder->set('price', 'stale after one failed delete', 'split', 600);
$split_token = bin2hex(random_bytes(16));
$wpdb->replace($wpdb->base_prefix . 'options', ['option_name' => $split_marker . '_claim', 'option_value' => $split_token, 'autoload' => 'no']);
$check(false, $client($split_prefix)->get('price', 'split', true));
$split_holder->set('lock', 'acquired after the recovery', 'split', 600);
$wpdb->replace($wpdb->base_prefix . 'options', ['option_name' => $split_marker, 'option_value' => $split_token, 'autoload' => 'no']);
$check('acquired after the recovery', $client($split_prefix)->get('lock', 'split', true));
$check(null, $option_value($split_marker));
$delete_markers($split_marker);

$legacy_prefix = $prefix . '-legacy';
$legacy_marker = 'orchard_object_cache_recovery_' . hash('sha256', $legacy_prefix);
$legacy_root = 'orchard:v1:' . hash('sha256', $legacy_prefix);
$delete_markers($legacy_marker);
$legacy_worker = $client($legacy_prefix);
$legacy_worker->get('warm-up', 'legacy', true);
$legacy_token = bin2hex(random_bytes(16));
$wpdb->replace($wpdb->base_prefix . 'options', ['option_name' => $legacy_marker, 'option_value' => $legacy_token, 'autoload' => 'no']);
$redis->set($legacy_root . ':recovered:' . $legacy_token, '1', ['EX' => 60]);
$legacy_worker->set('hours', 'repopulated after the 1.3.16 invalidation', 'legacy');
$legacy_failing = new Cache(new Store($offline_config, $legacy_prefix), true, 1);
$legacy_failing->delete('hours', 'legacy');
$check(true, is_string($option_value($legacy_marker . '_claim')));
$check(false, $client($legacy_prefix)->get('hours', 'legacy', true));
$check(null, $option_value($legacy_marker));
$check(null, $option_value($legacy_marker . '_claim'));

$legacy_worker->set('hours', 'stale', 'legacy');
$legacy_failing->delete('hours', 'legacy');
$wpdb->delete($wpdb->base_prefix . 'options', ['option_name' => $legacy_marker]);
$check(false, $client($legacy_prefix)->get('hours', 'legacy', true));
$check(null, $option_value($legacy_marker . '_claim'));

$legacy_worker->set('hours', 'stale', 'legacy');
$wpdb->replace($wpdb->base_prefix . 'options', ['option_name' => $legacy_marker, 'option_value' => bin2hex(random_bytes(16)), 'autoload' => 'no']);
$check(false, $client($legacy_prefix)->get('hours', 'legacy', true));
$check(null, $option_value($legacy_marker));
$redis->unlink($legacy_root . ':recovered:' . $legacy_token);
$saved_target = get_site_option('orchard_object_cache_uninstall_target');
$neighbor = new Cache(Orchard\ObjectCache\make_store(), true, 1);
try {
    $neighbor->set('opening-hours', 'neighbor data', 'neighbor', 600);
    update_site_option('orchard_object_cache_uninstall_target', 'target-of-the-namespace-this-installation-used');
    $remember = new ReflectionMethod(Plugin::class, 'remember_namespace');
    if (PHP_VERSION_ID < 80100) { $remember->setAccessible(true); }
    $remember->invoke(null);
    $check('target-of-the-namespace-this-installation-used', get_site_option('orchard_object_cache_uninstall_target'));
    $check('unavailable', Plugin::remove_recorded_namespace(new Store($config, null)));
    $check('target-of-the-namespace-this-installation-used', get_site_option('orchard_object_cache_uninstall_target'));
    $check('changed', Plugin::remove_recorded_namespace());
    $check('neighbor data', $neighbor->get('opening-hours', 'neighbor', true));
    $check(false, get_site_option('orchard_object_cache_uninstall_target'));
} finally {
    $neighbor->delete('opening-hours', 'neighbor');
    false === $saved_target ? delete_site_option('orchard_object_cache_uninstall_target') : update_site_option('orchard_object_cache_uninstall_target', $saved_target);
}
$signed_prefix = $prefix . '-signed';
$signed_writer = $client($signed_prefix, ['signing_key' => 'fixture-signing-key'] + $config);
$signed_reader = $client($signed_prefix, ['signing_key' => 'fixture-signing-key'] + $config);
$other_key_reader = $client($signed_prefix, ['signing_key' => 'another-key'] + $config);
$unsigned_client = $client($signed_prefix);
$signed_writer->set('page', ['title' => 'signed'], 'signing', 60);
$check(['title' => 'signed'], $signed_reader->get('page', 'signing', true));
$check(false, $unsigned_client->get('page', 'signing', true));
$signed_writer->set('page', ['title' => 'signed again'], 'signing', 60);
$check(false, $other_key_reader->get('page', 'signing', true));
$unsigned_client->set('injected', new ArrayObject(['planted']), 'signing', 60);
$check(false, $signed_reader->get('injected', 'signing', true));
$codec = static function (Cache $cache) {
    return [
        \Closure::bind(fn(array $entry, string $scope, $key) => $this->encode($entry, $scope, $key), $cache, $cache),
        \Closure::bind(fn(string $wire, string $scope, $key) => $this->decode($wire, $scope, $key), $cache, $cache),
    ];
};
[$sign, $verify] = $codec($signed_writer);
$future = sprintf('%.3F', microtime(true) + 60);
$wire = $sign(['value', $future], '1:signing', 'page');
$check(['value', $future], $verify($wire, '1:signing', 'page'));
$check(null, $verify($wire, '1:signing', 'other-page'));
$check(null, $verify($wire, '1:other-group', 'page'));
$check(null, $verify($wire, 'g:signing', 'page'));
[, $neighbor_verify] = $codec($client($signed_prefix . '-neighbor', ['signing_key' => 'fixture-signing-key'] + $config));
$check(null, $neighbor_verify($wire, '1:signing', 'page'));
$check(null, $verify($sign(['value', $future], '1:sign', 'ingpage'), '1:signing', 'page'));
$check(['value', $future], $verify($sign(['value', $future], '1:signing', 12), '1:signing', '12'));
// Signed entries lacking a positive finite deadline (including legacy 1.3.19 zero-expiry envelopes) are rejected.
foreach ([0, '0', -1, INF, NAN, 'not-a-deadline', false] as $bad_deadline) {
    $check(null, $verify($sign(['legacy', $bad_deadline], '1:signing', 'page'), '1:signing', 'page'));
}
foreach ([false, '', ['secret'], 0] as $invalid_key) {
    $invalid_store = new Store(['signing_key' => $invalid_key] + $config, $signed_prefix);
    $check('Invalid Redis signing key. Set signing_key to a non-empty string or remove it.', $invalid_store->error);
    $invalid_client = new Cache($invalid_store, true, 1);
    $check(false, $invalid_client->get('injected', 'signing', true));
    $check(false, $invalid_client->health() === '');
}
$vector_store = new Store(['signing_key' => 'fixture-signing-key'] + $config, 'signing-vector');
$check('2dc21677afb46de0f13a7eaf629962baa6445e499c0f59be6f602d17ce0cf543', bin2hex($vector_store->signature('1:signing', 'page', 'payload')));
global $wpdb;
$misconfigured_recovery = 'orchard_object_cache_recovery_' . hash('sha256', $signed_prefix);
$delete_markers($misconfigured_recovery);
$check(true, $signed_writer->set('page', 'before misconfiguration', 'signing', 60));
(new Cache(new Store(['signing_key' => ''] + $config, $signed_prefix), true, 1))->set('page', 'changed while misconfigured', 'signing', 60);
$check(true, is_string($option_value($misconfigured_recovery)));
$restored = $client($signed_prefix, ['signing_key' => 'fixture-signing-key'] + $config);
$check(false, $restored->get('page', 'signing', true));
$check(null, $option_value($misconfigured_recovery));
$check(null, $option_value($misconfigured_recovery . '_claim'));
$active_cache = Plugin::active();
$calls_before_status = $active_cache->metrics()['redis_calls'];
$check('', Plugin::current_issue());
$check('Connected', Plugin::current_status());
$check($calls_before_status, $active_cache->metrics()['redis_calls']);
$dashboard_status = static function () {
    ob_start();
    orchard_object_cache_dashboard_status();
    return ob_get_clean();
};
$check(true, str_contains($dashboard_status(), 'Connected'));
$untried_cache = $client($prefix . '-untried');
$GLOBALS['wp_object_cache'] = $untried_cache;
try {
    $check('', Plugin::current_issue());
    $check('Not contacted yet on this page load', Plugin::current_status());
    $check(0, $untried_cache->metrics()['redis_calls']);
    $untried_markup = $dashboard_status();
    $check(true, str_contains($untried_markup, 'Not contacted yet on this page load'));
    $check(false, str_contains($untried_markup, 'Connected'));
    $GLOBALS['wp_object_cache'] = new Cache(new Store(['host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.1, 'tls' => false] + $config, $prefix . '-unreachable-status'), true, 1);
    $GLOBALS['wp_object_cache']->get('anything', 'status', true);
    $check(true, Plugin::current_status() !== '' && Plugin::current_status() === Plugin::current_issue());
    $check(false, str_contains($dashboard_status(), 'Connected'));
} finally {
    $GLOBALS['wp_object_cache'] = $active_cache;
}
global $wpdb;
$unconfirmed_add_prefix = $prefix . '-unconfirmed-add';
$unconfirmed_add_marker = 'orchard_object_cache_recovery_' . hash('sha256', $unconfirmed_add_prefix);
$delete_markers($unconfirmed_add_marker);
$unreachable = new Cache(new Store(['host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.1, 'tls' => false] + $config, $unconfirmed_add_prefix), true, 1);
$recorded = static function () use ($wpdb, $unconfirmed_add_marker) {
    return is_string($wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->base_prefix}options WHERE option_name = %s", $unconfirmed_add_marker)));
};
$check(false, $unreachable->add('lock', 1, 'unconfirmed'));
$check(false, $recorded());
$check(1, $unreachable->get('lock', 'unconfirmed'));
$check(false, $unreachable->add('lock', 2, 'unconfirmed'));
$check(1, $unreachable->get('lock', 'unconfirmed'));
$check(['alloptions'=>false], $unreachable->add_multiple(['alloptions'=>['siteurl'=>'https://example.test']], 'unconfirmed'));
$check(['siteurl'=>'https://example.test'], $unreachable->get('alloptions', 'unconfirmed'));
$check(false, $unreachable->incr('counter', 1, 'unconfirmed'));
$check(false, $recorded());
$fail_on = static function (string $op) use ($config, $unconfirmed_add_prefix) {
    $store = new Store($config, $unconfirmed_add_prefix);
    \Closure::bind(function () use ($op) {
        $this->connect();
        $this->redis = new class($this->redis, $op) {
            public function __construct(private $redis, private string $op) {}
            public function evalSha($sha, $params, $keys) {
                if ($params[1] === $this->op) {
                    throw new RedisException('read error on connection');
                }
                return $this->redis->evalSha($sha, $params, $keys);
            }
            public function __call($name, $args) {
                return $this->redis->$name(...$args);
            }
        };
    }, $store, get_class($store))();
    return new Cache($store, true, 1);
};
$check(false, $fail_on('add')->add('lock', 1, 'unconfirmed'));
$check(true, $recorded());
$delete_markers($unconfirmed_add_marker);
$expired_ahead = $fail_on('add');
$client($unconfirmed_add_prefix)->set_multiple(['first'=>1, 'second'=>2, 'expiring'=>3], 'prefetched-expiry', 1);
$expired_ahead->get('first', 'prefetched-expiry');
$expired_ahead->get('second', 'prefetched-expiry');
usleep(1100000);
$check(false, $expired_ahead->add('expiring', 30, 'prefetched-expiry'));
$check(30, $expired_ahead->get('expiring', 'prefetched-expiry'));
$delete_markers($unconfirmed_add_marker);
if (function_exists('gzcompress') && function_exists('gzuncompress')) {
    $compressing_writer = $client($unconfirmed_add_prefix);
    \Closure::bind(function () { $this->compress = true; }, $compressing_writer, $compressing_writer)();
    $large_value = str_repeat('A', 1048576);
    $compressing_writer->set_multiple(['first'=>1, 'second'=>2, 'large'=>$large_value], 'prefetched-live', 60);
    $repeated_adds = $fail_on('add');
    $repeated_adds->get('first', 'prefetched-live');
    $repeated_adds->get('second', 'prefetched-live');
    for ($i = 0; $i < 40; ++$i) {
        $check(false, $repeated_adds->add('large', $i, 'prefetched-live'));
    }
    $check($large_value, $repeated_adds->get('large', 'prefetched-live'));
    $check(true, \Closure::bind(fn() => $this->decompressed_bytes, $repeated_adds, $repeated_adds)() < 2 * strlen($large_value));
    $delete_markers($unconfirmed_add_marker);
}
$client($unconfirmed_add_prefix)->set('counter', 5, 'unconfirmed');
$check(false, $fail_on('cas')->incr('counter', 1, 'unconfirmed'));
$check(true, $recorded());
$delete_markers($unconfirmed_add_marker);
$script_failure = static function (string $redis_error): string {
    return (static function () use ($redis_error) { return self::script_failure_message($redis_error); })->bindTo(null, Store::class)();
};
$cluster_message = 'Redis rejected the cache script because the endpoint is a Redis Cluster or a proxy that requires declared keys. Use a standalone Redis server.';
$check($cluster_message, $script_failure("CROSSSLOT Keys in request don't hash to the same slot"));
$check($cluster_message, $script_failure('ERR Error running script: Lua script attempted to access a non local key in a cluster node'));
$check($cluster_message, $script_failure('MOVED 3999 127.0.0.1:6381'));
$check('Redis command failed. Check endpoint, ACLs and memory.', $script_failure('OOM command not allowed when used memory > maxmemory'));
$cluster_store = static function (callable $eval_sha, callable $eval) use ($config, $prefix) {
    $store = new Store($config, $prefix . '-cluster');
    \Closure::bind(function () use ($eval_sha, $eval) {
        $this->connect();
        $this->redis = new class($this->redis, $eval_sha, $eval) {
            public $last_error = null;
            public function __construct(private $redis, private $eval_sha, private $eval) {}
            public function evalSha(...$args) { return ($this->eval_sha)($this); }
            public function eval(...$args) { return ($this->eval)($this); }
            public function getLastError() { return $this->last_error; }
            public function clearLastError() { $this->last_error = null; return true; }
            public function __call($name, $args) { return $this->redis->$name(...$args); }
        };
    }, $store, $store)();
    return $store;
};
$noscript = static function ($redis) { $redis->last_error = 'NOSCRIPT No matching script. Please use EVAL.'; return false; };
$undeclared = static function () { throw new RedisException("ERR Error running script: Lua script attempted to access a non local key in a cluster node"); };
$fallback_store = $cluster_store($noscript, $undeclared);
$check(false, (new Cache($fallback_store, true, 1))->get('anything', 'cluster', true));
$check($cluster_message, $fallback_store->error);
$fallback_error_store = $cluster_store($noscript, static function ($redis) { $redis->last_error = "CROSSSLOT Keys in request don't hash to the same slot"; return false; });
$check(false, (new Cache($fallback_error_store, true, 1))->get('anything', 'cluster', true));
$check($cluster_message, $fallback_error_store->error);
$direct_store = $cluster_store($undeclared, static function () { throw new LogicException('The fallback must not run.'); });
$check(false, (new Cache($direct_store, true, 1))->get('anything', 'cluster', true));
$check($cluster_message, $direct_store->error);
$translate_cluster = static fn($translated, $original) => $original === $cluster_message ? 'Utilisez un serveur Redis autonome.' : $translated;
add_filter('gettext_orchard-object-cache', $translate_cluster, 10, 2);
try {
    $check('Utilisez un serveur Redis autonome.', Plugin::error_message($cluster_message));
} finally {
    remove_filter('gettext_orchard-object-cache', $translate_cluster);
}
$socket_property = new ReflectionProperty(Store::class, 'socket');
if (PHP_VERSION_ID < 80100) { $socket_property->setAccessible(true); }
$single_connection_store = new Store(Orchard\ObjectCache\settings(), $prefix);
$single_connection = new Cache($single_connection_store, true, 1);
$single_connection->set_multiple(array_fill(0, 20, 'value'), 'one-connection', 60);
$single_connection->flush_runtime();
for ($i = 0; $i < 20; ++$i) { $check('value', $single_connection->get($i, 'one-connection', true)); }
$check(null, $socket_property->getValue($single_connection_store));
// Two colliding paths keep independent plans even when their read order changes.
$paths = ['/fixture-plan-0'];
$slot = substr(hash('sha256', $paths[0]), 0, 3);
for ($i = 1; count($paths) < 2; ++$i) {
    $path = '/fixture-plan-' . $i;
    if (substr(hash('sha256', $path), 0, 3) === $slot) { $paths[] = $path; }
}
$last_plans = null;
foreach ([true, false] as $ascending) {
    foreach ($paths as $path) {
        $learner = $client($prefix . '-plan-bucket');
        $learner->start_route($path);
        foreach ($ascending ? ['a','b','c'] : ['c','b','a'] as $key) { $learner->get($key, 'posts'); }
        $learner->finish_route();
    }
    $plans = $client($prefix . '-plan-bucket')->get(hexdec($slot), 'orchard-url-plans', true);
    $check(2, count($plans));
    if (null !== $last_plans) { $check($last_plans, $plans); }
    $last_plans = $plans;
}
// A sibling rewrite cannot renew a plan that expired while sharing the slot.
$expired_id = hash('sha256', $paths[0]);
$active_id = hash('sha256', $paths[1]);
$plans[$expired_id]['saved'] = time() - 86401;
$plans[$active_id]['saved'] = time() - 4000;
$learner = $client($prefix . '-plan-bucket');
$learner->set(hexdec($slot), $plans, 'orchard-url-plans', 86400);
$learner->start_route($paths[1]);
foreach (['a','b','c'] as $key) { $learner->get($key, 'posts'); }
$learner->finish_route();
$check([$active_id], array_keys($learner->get(hexdec($slot), 'orchard-url-plans', true)));

// A nil reply with an error differs from a genuine miss, even with a valid generation.
foreach ([false, true] as $fail_get) {
    $pipeline_store = new Store($config, $prefix);
    $pipeline_client = new Cache($pipeline_store, true, 1);
    $pipeline_client->set_multiple(['key' => 'local'] + array_fill(0, 130, 'seed'), 'pipeline', 600);
    $scope = \Closure::bind(fn() => $this->scope('pipeline'), $pipeline_client, $pipeline_client)();
    \Closure::bind(function () use ($scope, $fail_get) {
        $this->redis = new class($this->generations[$scope], $fail_get) {
            private $error = 'prior error';
            public function __construct(private $generation, private $fail) {}
            public function clearLastError() { $this->error = null; }
            public function getLastError() { return $this->error; }
            public function multi($mode) { return $this; }
            public function get($key) { return $this; }
            public function hGet($key, $field) { return $this; }
            public function exec() {
                if ($this->fail) { $this->error = 'GET failed'; }
                return [false, $this->generation];
            }
        };
    }, $pipeline_store, $pipeline_store)();
    $check($fail_get ? 'local' : false, $pipeline_client->get('key', 'pipeline', true, $found));
    $check($fail_get, $found);
    $check($fail_get, $pipeline_store->error !== '');
}
$version = $redis->info('server')['redis_version'];
// Modern hashes must switch before a batch can exceed 128 fields (128 + 256 and crossing below 128) while preserving field TTLs.
$add_group = 'growth-via-add';
$check(true, $a->add('short', 'expires', $add_group, 1));
$check(true, $a->add('keep', 'stay', $add_group, 60));
for ($i = 0; $i < 126; ++$i) {
    $check(true, $a->add('k' . $i, $i, $add_group, 60));
}
$base_token = (string) $redis->hGet($root, 'b1:' . $add_group);
if (version_compare($version, '7.4.0', '>=')) {
    $check('~', substr($base_token, 0, 1));
    $check(128, $redis->hLen($root . ':' . $base_token));
}
$batch_256 = [];
for ($i = 0; $i < 256; ++$i) {
    $batch_256['m' . $i] = 'x';
}
$added_256 = $a->add_multiple($batch_256, $add_group, 60);
$check(256, count(array_filter($added_256)));
if (version_compare($version, '7.4.0', '>=')) {
    $mixed_token = (string) $redis->hGet($root, 'b1:' . $add_group);
    $check(true, str_starts_with($mixed_token, '+' . $base_token . ':'));
    $check(128, $redis->hLen($root . ':' . $base_token));
}
$check(false, $b->add('keep', 'duplicate', $add_group, 60));
$check('stay', $b->get('keep', $add_group, true));
$check('x', $b->get('m255', $add_group, true));
usleep(1200000);
$check(false, $b->get('short', $add_group, true, $found));
$check(false, $found);
$check('stay', $b->get('keep', $add_group, true));
$check('x', $b->get('m0', $add_group, true));
$a->flush_group($add_group);

$cross_group = 'growth-crossing-128';
for ($i = 0; $i < 100; ++$i) {
    $check(true, $a->add('p' . $i, $i, $cross_group, 60));
}
$cross_base = (string) $redis->hGet($root, 'b1:' . $cross_group);
if (version_compare($version, '7.4.0', '>=')) {
    $check('~', substr($cross_base, 0, 1));
    $check(100, $redis->hLen($root . ':' . $cross_base));
}
$batch_40 = [];
for ($i = 0; $i < 40; ++$i) {
    $batch_40['c' . $i] = 'y';
}
$check(40, count(array_filter($a->add_multiple($batch_40, $cross_group, 60))));
if (version_compare($version, '7.4.0', '>=')) {
    $check(true, str_starts_with((string) $redis->hGet($root, 'b1:' . $cross_group), '+' . $cross_base . ':'));
    $check(100, $redis->hLen($root . ':' . $cross_base));
}
$check(0, $b->get('p0', $cross_group, true));
$check('y', $b->get('c39', $cross_group, true));
$a->flush_group($cross_group);

// IPv6 host normalization and invalid bracket rejection.
$check('[::1]', Orchard\ObjectCache\Orchard_Object_Connection::normalize_host('::1', true));
$check('[::1]', Orchard\ObjectCache\Orchard_Object_Connection::normalize_host('[::1]', true));
$check('::1', Orchard\ObjectCache\Orchard_Object_Connection::normalize_host('[::1]', false));
$check('redis.example', Orchard\ObjectCache\Orchard_Object_Connection::normalize_host('redis.example', true));
$bad_host_store = new Store(['host' => '[127.0.0.1]'] + $config, $prefix . '-bad-host');
$check(false, (new Cache($bad_host_store, true, 1))->get('k', 'bad-host', true));
$check('Invalid Redis connection settings.', $bad_host_store->error);

// Open-circuit set() skips encoding and degrades locally like set_multiple(), while still recording recovery.
$fallback_prefix = $prefix . '-open-set';
$fallback_marker = 'orchard_object_cache_recovery_' . hash('sha256', $fallback_prefix);
$delete_markers($fallback_marker);
$open_store = new Store($config, $fallback_prefix);
$open_store->error = 'Redis unavailable in this request.';
$open_cache = new Cache($open_store, true, 1);
$closure = static function () { return 'local-only'; };
$check(true, $open_cache->set('fn', $closure, 'open-set', 60));
$got_closure = $open_cache->get('fn', 'open-set');
$check(true, $got_closure instanceof Closure);
$check('local-only', $got_closure());
$check(true, is_string($option_value($fallback_marker)));
$delete_markers($fallback_marker);

// Signed automatic-namespace writes with unavailable identity degrade locally instead of failing set().
$missing_id_store = new Store(['signing_key' => 'fixture-signing-key'] + $config, static fn() => [null, null, null], true);
$missing_id_cache = new Cache($missing_id_store, true, 1);
$check(true, $missing_id_cache->set('k', 'local-fallback', 'signed-fallback', 60));
$check('local-fallback', $missing_id_cache->get('k', 'signed-fallback'));
$check(['k2' => true], $missing_id_cache->set_multiple(['k2' => 'bulk-fallback'], 'signed-fallback', 60));
$check('bulk-fallback', $missing_id_cache->get('k2', 'signed-fallback'));
$delete_markers('orchard_object_cache_recovery_auto');

// Per-request decompression budget caps expansion without discarding valid Redis entries.
if (function_exists('gzcompress') && function_exists('gzuncompress')) {
    $budget_prefix = $prefix . '-decompress-budget';
    $budget_writer = $client($budget_prefix);
    \Closure::bind(function () { $this->compress = true; }, $budget_writer, $budget_writer)();
    $chunk = str_repeat('A', 7340032);
    for ($i = 0; $i < 5; ++$i) {
        $check(true, $budget_writer->set('blob-' . $i, $chunk, 'budget', 60));
    }
    $budget_reader = $client($budget_prefix);
    for ($i = 0; $i < 4; ++$i) {
        $check($chunk, $budget_reader->get('blob-' . $i, 'budget', true));
    }
    $check(false, $budget_reader->get('blob-4', 'budget', true, $budget_found));
    $check(false, $budget_found);
    // The 5th entry was not discarded from Redis and remains readable by a fresh request or after flush_runtime().
    $check($chunk, $client($budget_prefix)->get('blob-4', 'budget', true));
    $check(true, $budget_reader->flush_runtime());
    $check($chunk, $budget_reader->get('blob-4', 'budget', true));
    $budget_writer->flush_group('budget');
}

// Signed zero-expiry entries embed a bounded ~7-day deadline inside the signed envelope,
// legacy 1.3.19 zero-expiry signed envelopes read as misses and are discarded, and unsigned zero-expiry keeps deadline 0.
$zero_signed_writer = $client($signed_prefix, ['signing_key' => 'fixture-signing-key'] + $config);
$zero_signed_reader = $client($signed_prefix, ['signing_key' => 'fixture-signing-key'] + $config);
$before_zero = microtime(true);
$check(true, $zero_signed_writer->set('zero-ttl', 'bounded', 'signing-zero', 0));
$zero_deadline = \Closure::bind(fn() => $this->local['b1:signing-zero']['zero-ttl'][1] ?? 0, $zero_signed_writer, $zero_signed_writer)();
$check(true, is_string($zero_deadline) && (float) $zero_deadline >= $before_zero + 604700 && (float) $zero_deadline <= microtime(true) + 604810);
$check('bounded', $zero_signed_reader->get('zero-ttl', 'signing-zero', true));
$expired_signed_wire = $sign(['replayed', sprintf('%.3F', microtime(true) - 1)], 'b1:signing-zero', 'zero-ttl');
$check(null, $verify($expired_signed_wire, 'b1:signing-zero', 'zero-ttl'));
// Upgrade regression from 1.3.19: exact previous-release signed envelope with deadline 0 stored in Redis.
$signed_root = 'orchard:v1:' . hash('sha256', $signed_prefix);
$signed_gen = (string) $redis->hGet($signed_root, 'b1:signing-zero');
$legacy_1319_payload = serialize(['legacy-1.3.19', 0]);
$legacy_1319_store = new Store(['signing_key' => 'fixture-signing-key'] + $config, $signed_prefix);
$legacy_1319_wire = "\x00OCS1" . $legacy_1319_store->signature('b1:signing-zero', 'legacy-zero', $legacy_1319_payload) . $legacy_1319_payload;
if (str_starts_with($signed_gen, '~') || str_starts_with($signed_gen, '!')) {
    $redis->hSet($signed_root . ':' . $signed_gen, 'legacy-zero', $legacy_1319_wire);
} else {
    $redis->set($signed_root . ':' . $signed_gen . ':legacy-zero', $legacy_1319_wire, ['EX' => 60]);
}
$check(false, $client($signed_prefix, ['signing_key' => 'fixture-signing-key'] + $config)->get('legacy-zero', 'signing-zero', true, $legacy_found));
$check(false, $legacy_found);
if (str_starts_with($signed_gen, '~') || str_starts_with($signed_gen, '!')) {
    $check(false, $redis->hGet($signed_root . ':' . $signed_gen, 'legacy-zero'));
} else {
    $check(false, $redis->get($signed_root . ':' . $signed_gen . ':legacy-zero'));
}
$zero_signed_writer->flush_group('signing-zero');
// Unsigned zero-expiry entries retain deadline 0 and remain readable.
$check(true, $a->set('unsigned-zero', 'ok', 'unsigned-zero', 0));
$unsigned_deadline = \Closure::bind(fn() => $this->local['b1:unsigned-zero']['unsigned-zero'][1] ?? null, $a, $a)();
$check(0, $unsigned_deadline);
$check('ok', $b->get('unsigned-zero', 'unsigned-zero', true));
$a->flush_group('unsigned-zero');

// Non-string credentials and invalid connection parameter types fail cleanly, while numeric string timeout is accepted.
foreach ([
    ['password' => false],
    ['username' => false],
    ['database' => false],
    ['database' => 'invalid'],
    ['port' => false],
    ['timeout' => NAN],
    ['timeout' => 'invalid'],
    ['timeout' => '0'],
] as $bad_setting) {
    $bad_store = new Store($bad_setting + $config, $prefix . '-bad-settings');
    $check(false, (new Cache($bad_store, true, 1))->get('k', 'bad-settings', true));
    $check('Invalid Redis connection settings.', $bad_store->error);
}
$string_timeout_store = new Store(['timeout' => '1.5'] + $config, $prefix . '-string-timeout');
$string_timeout_cache = new Cache($string_timeout_store, true, 1);
$check(true, $string_timeout_cache->set('k', 'ok', 'string-timeout', 60));
$check('', $string_timeout_store->error);
$string_timeout_cache->flush_group('string-timeout');

// Consecutive recovery full scans coalesce onto an unstarted pending full-scan sweep job.
$coalesce_prefix = $prefix . '-coalesce-recovery';
$coalesce_marker = 'orchard_object_cache_recovery_' . hash('sha256', $coalesce_prefix);
$coalesce_root   = 'orchard:v1:' . hash('sha256', $coalesce_prefix);
$delete_markers($coalesce_marker);
try {
    $coalesce_writer = $client($coalesce_prefix);
    $check(true, $coalesce_writer->set('item', 'v1', 'coalesce', 60));
    $wpdb->replace($wpdb->base_prefix . 'options', ['option_name' => $coalesce_marker . '_claim', 'option_value' => bin2hex(random_bytes(16)), 'autoload' => 'no']);
    $check(false, $client($coalesce_prefix)->get('item', 'coalesce', true));
    $check(1, (int) $redis->lLen($coalesce_root . ':pending-sweeps'));
    $check(true, $client($coalesce_prefix)->set('item', 'v2', 'coalesce', 60));
    $wpdb->replace($wpdb->base_prefix . 'options', ['option_name' => $coalesce_marker . '_claim', 'option_value' => bin2hex(random_bytes(16)), 'autoload' => 'no']);
    $check(false, $client($coalesce_prefix)->get('item', 'coalesce', true));
    $check(1, (int) $redis->lLen($coalesce_root . ':pending-sweeps'));
} finally {
    $delete_markers($coalesce_marker);
    $client($coalesce_prefix)->flush();
}

// URL prefetching skips requests with server/proxy auth headers.
$prepare_route = new ReflectionMethod(Plugin::class, 'prepare_route');
if (PHP_VERSION_ID < 80100) { $prepare_route->setAccessible(true); }
$saved_server = $_SERVER;
$saved_cookie = $_COOKIE;
$saved_is_home = $GLOBALS['wp_query']->is_home ?? false;
$route_filter_hits = 0;
$route_filter = static function () use (&$route_filter_hits) {
    ++$route_filter_hits;
    return false;
};
add_filter('orchard_object_cache_prefetch_url', $route_filter, 10, 2);
try {
    $_COOKIE = [];
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['PHP_AUTH_USER'], $_SERVER['REMOTE_USER'], $_SERVER['HTTP_CF_ACCESS_JWT_ASSERTION']);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/orchard-auth-header-check';
    $GLOBALS['wp_query']->is_home = true;
    $prepare_route->invoke(null, false);
    $check(1, $route_filter_hits);
    foreach (['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer tok', 'REMOTE_USER' => 'alice', 'HTTP_CF_ACCESS_JWT_ASSERTION' => 'jwt.token.here'] as $header => $val) {
        $_SERVER[$header] = $val;
        $prepare_route->invoke(null, false);
        unset($_SERVER[$header]);
    }
    $check(1, $route_filter_hits);
} finally {
    remove_filter('orchard_object_cache_prefetch_url', $route_filter);
    $_SERVER = $saved_server;
    $_COOKIE = $saved_cookie;
    $GLOBALS['wp_query']->is_home = $saved_is_home;
}

WP_CLI::success("$checks WordPress integration assertions passed against Redis $version.");
