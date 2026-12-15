<?php
/**
 * Check for read-only snippet runs (includes/mcp/read-only.php) against a real
 * WordPress + MySQL. Use a throwaway install: the check writes and drops tables.
 *
 *   php tests/read-only-check.php /path/to/wordpress
 *
 * Every snippet goes through the same core the REST route uses
 * (ajax_snippets_core_execute inside ajax_snippets_readonly_run).
 */

if (empty($argv[1]) || !is_file($argv[1] . '/wp-load.php')) {
    fwrite(STDERR, "usage: php tests/read-only-check.php /path/to/wordpress\n");
    exit(2);
}
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require $argv[1] . '/wp-load.php';
$plugin = dirname(__DIR__);
require_once $plugin . '/includes/ajax-handlers.php';
require_once $plugin . '/includes/mcp/snippet-core.php';
require_once $plugin . '/includes/mcp/read-only.php';
require_once $plugin . '/includes/mcp/read-only-io.php';

$failures = 0;
function check($name, $ok)
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}
function ro($code)
{
    ajax_snippets_readonly_check_code("<?php\n" . $code);
    return ajax_snippets_readonly_run(function () use ($code) {
        return ajax_snippets_core_execute("<?php\n" . $code);
    })['return'];
}
/** Straight from the database, past any cache. */
function db_option($name)
{
    global $wpdb;
    return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
}
function posts_count()
{
    global $wpdb;
    return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts}");
}

global $wpdb;
update_option('ajax_snippets_ro_probe', 'before');
delete_option('ajax_snippets_ro_new');
$blogname = db_option('blogname');
$posts    = posts_count();

// Reads come back.
check('get_option reads', ro("return get_option('ajax_snippets_ro_probe');") === 'before');
check('$wpdb reads', (int) ro("global \$wpdb; return \$wpdb->get_var(\"SELECT COUNT(*) FROM {\$wpdb->posts}\");") === $posts);
check('read sees own write inside the run', ro("update_option('ajax_snippets_ro_probe', 'during'); wp_cache_delete('alloptions', 'options'); return get_option('ajax_snippets_ro_probe');") === 'during');

// Writes do not stay.
ro("update_option('ajax_snippets_ro_probe', 'after'); update_option('ajax_snippets_ro_new', 1);");
check('update_option rolled back', db_option('ajax_snippets_ro_probe') === 'before' && db_option('ajax_snippets_ro_new') === null);
check('get_option after the run', get_option('ajax_snippets_ro_probe') === 'before');

$id = ro("return wp_insert_post(['post_title' => 'ro probe', 'post_status' => 'publish', 'post_type' => 'post']);");
check('wp_insert_post ran inside', is_int($id) && $id > 0);
check('wp_insert_post rolled back', posts_count() === $posts && get_post($id) === null);

ro("global \$wpdb; \$wpdb->query(\"UPDATE {\$wpdb->options} SET option_value = 'hacked' WHERE option_name = 'blogname'\");");
check('$wpdb UPDATE rolled back', db_option('blogname') === $blogname);

// Mail is not sent.
$sent = 0;
add_action('phpmailer_init', function () use (&$sent) { $sent++; });
$mail = ro("return wp_mail('nobody@example.com', 'ro', 'body');");
check('wp_mail returns false and never reaches PHPMailer', $mail === false && $sent === 0);

// A statement that would commit is refused, and what came before is still undone.
$threw = false;
try {
    ro("update_option('ajax_snippets_ro_probe', 'ddl'); global \$wpdb; \$wpdb->query('CREATE TABLE ajax_snippets_ro_t (id INT) ENGINE=InnoDB');");
} catch (\RuntimeException $e) {
    $threw = strpos($e->getMessage(), 'statement refused') !== false;
}
check('DDL refused', $threw);
check('DDL did not commit earlier writes', db_option('ajax_snippets_ro_probe') === 'before'
    && !$wpdb->get_var("SHOW TABLES LIKE 'ajax_snippets_ro_t'"));
foreach (['COMMIT', 'SET autocommit = 1', 'LOCK TABLES wp_options WRITE', "SELECT 1 INTO OUTFILE '/tmp/x'"] as $sql) {
    $threw = false;
    try {
        ro("global \$wpdb; \$wpdb->query(" . var_export($sql, true) . ");");
    } catch (\RuntimeException $e) {
        $threw = true;
    }
    check("refused: $sql", $threw);
}

// An error in the snippet still rolls back.
try {
    ro("update_option('ajax_snippets_ro_probe', 'boom'); throw new Exception('boom');");
} catch (\Exception $e) {
}
check('rollback after an exception', db_option('ajax_snippets_ro_probe') === 'before');

// Other side doors.
check('HTTP refused', is_wp_error(ro("return wp_remote_get('https://example.com/');")));
$file = WP_CONTENT_DIR . '/ajax-snippets-ro-probe.txt';
$put  = ro("WP_Filesystem(); global \$wp_filesystem; return [\$wp_filesystem->put_contents(" . var_export($file, true) . ", 'x'), \$wp_filesystem->exists(ABSPATH . 'wp-load.php')];");
check('WP_Filesystem cannot write, can read', $put === [false, true] && !file_exists($file));
ro("wp_cache_set('ro_key', 'v', 'ro_group'); return wp_cache_get('ro_key', 'ro_group');");
check('object cache writes stay in the run', wp_cache_get('ro_key', 'ro_group') === false);

// After the run the connection is back to normal: writes outside are kept.
update_option('ajax_snippets_ro_probe', 'kept');
check('autocommit back after the run', db_option('ajax_snippets_ro_probe') === 'kept');

// A table that ignores ROLLBACK can be read, never written; the rest of the run works as usual.
$wpdb->query('CREATE TABLE ajax_snippets_ro_myisam (id INT) ENGINE=MyISAM');
$wpdb->query('CREATE TABLE ajax_snippets_ro_mem (id INT) ENGINE=MEMORY');
$wpdb->query('INSERT INTO ajax_snippets_ro_myisam VALUES (1)');
check('MyISAM present: reads work', (int) ro("global \$wpdb; return \$wpdb->get_var('SELECT COUNT(*) FROM ajax_snippets_ro_myisam');") === 1);
ro("update_option('ajax_snippets_ro_probe', 'myisam');");
check('MyISAM present: InnoDB writes still rolled back', db_option('ajax_snippets_ro_probe') === 'kept');
foreach ([
    'INSERT INTO ajax_snippets_ro_myisam VALUES (2)',
    'UPDATE `ajax_snippets_ro_myisam` SET id = 3',
    'DELETE FROM ajax_snippets_ro_mem',
    'REPLACE INTO ajax_snippets_ro_mem VALUES (4)',
    "UPDATE {$wpdb->options} o JOIN ajax_snippets_ro_myisam m ON m.id = 1 SET m.id = 5",
] as $sql) {
    $threw = false;
    try {
        ro("global \$wpdb; \$wpdb->query(" . var_export($sql, true) . ");");
    } catch (\RuntimeException $e) {
        $threw = strpos($e->getMessage(), 'not InnoDB') !== false;
    }
    check("non-InnoDB write refused: $sql", $threw);
}
check('MyISAM row untouched', (int) $wpdb->get_var('SELECT COUNT(*) FROM ajax_snippets_ro_myisam WHERE id = 1') === 1
    && (int) $wpdb->get_var('SELECT COUNT(*) FROM ajax_snippets_ro_myisam') === 1);
check('similar name is not matched', ro("global \$wpdb; return \$wpdb->query(\"UPDATE {\$wpdb->options} SET option_value = 'x' WHERE option_name = 'ajax_snippets_ro_myisam_x'\");") === 0);
$wpdb->query('DROP TABLE ajax_snippets_ro_myisam');
$wpdb->query('DROP TABLE ajax_snippets_ro_mem');

// PHP's own file I/O, from the snippet or from code it calls.
$dir   = WP_CONTENT_DIR . '/ajax-snippets-ro-dir';
$keep  = WP_CONTENT_DIR . '/ajax-snippets-ro-keep.txt';
file_put_contents($keep, 'original');
$f = var_export($file, true);
$k = var_export($keep, true);
$d = var_export($dir, true);
$res = ro("return [
    @file_put_contents($f, 'x'), @fopen($k, 'a'), @fopen($k, 'r+'), @unlink($k), @rename($k, $f),
    @mkdir($d), @touch($k), @chmod($k, 0777), @copy($k, $f), @file_put_contents('php://filter/resource=' . $k, 'y'),
];");
check('file writes refused', $res === array_fill(0, 10, false));
check('files untouched', !file_exists($file) && !is_dir($dir) && file_get_contents($keep) === 'original');
$res = ro("return [file_get_contents($k), file_exists($k), file_exists($f), is_dir(WP_CONTENT_DIR), count(scandir(WP_CONTENT_DIR)) > 2, filesize($k)];");
check('file reads work', $res === ['original', true, false, true, true, 8]);
$res = ro("require_once ABSPATH . 'wp-admin/includes/plugin.php'; require_once ABSPATH . 'wp-admin/includes/class-wp-debug-data.php'; return [is_array(get_plugins()), class_exists('WP_Debug_Data')];");
check('include works inside the run', $res === [true, true]);
check('writes work again after the run', file_put_contents($file, 'x') === 1 && unlink($file));

// Network outside the WP HTTP API: stream wrappers and curl in a plugin's own code.
function ajax_snippets_ro_sdk_probe()
{
    $c = curl_init('http://example.com/');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5]);
    curl_exec($c);
    return curl_error($c);
}
check('https:// stream refused', ro("return @file_get_contents('https://example.com/');") === false);
$err = ro('return ajax_snippets_ro_sdk_probe();');
check('curl goes to the dead proxy: ' . $err, strpos($err, '127.0.0.1') !== false);
check('curl env restored after the run', strpos((string) ajax_snippets_ro_sdk_probe(), '127.0.0.1') === false);

// A write on a connection the transaction does not cover is refused.
$threw = false;
try {
    ro("global \$wpdb; \$wpdb->db_connect(); update_option('ajax_snippets_ro_probe', 'reconnect');");
} catch (\RuntimeException $e) {
    $threw = strpos($e->getMessage(), 'connection changed') !== false;
}
check('write after reconnect refused', $threw && db_option('ajax_snippets_ro_probe') !== 'reconnect');

// The source check: refused before anything runs, and everyday reads pass.
foreach ([
    "exec('id');", "\\exec('id');", "return shell_exec('id');", '`id`;', "eval('return 1;');",
    "\$f = 'exec'; \$f('id');", "array_map('system', ['id']);", "call_user_func('exec', 'id');",
    "(new ReflectionFunction('exec'))->invoke('id');", "new PDO('mysql:');", "\$x = new wpdb('u', 'p', 'd', 'h');",
    "global \$wpdb; \$wpdb->dbh->query('COMMIT');", "global \$wpdb; \$p = 'x'; return \$wpdb->\$p;",
    "global \$wpdb; return ((array) \$wpdb)[\"\\0*\\0dbh\"];", "remove_all_filters('query');",
    "global \$wp_filter; unset(\$wp_filter['query']);", "stream_wrapper_restore('file');", "mail('a@b.c', 's', 'b');",
    "\$c = curl_init();", "fsockopen('localhost', 25);", "use function exec as e; e('id');", "class_alias('PDO', 'P');",
    "tempnam('/tmp', 'x');", "register_shutdown_function(function () {});", "\$o = 'ReflectionFunction'; new \$o('exec');",
    "('ex' . 'ec')('id');", "ini_set('allow_url_include', '1');", "putenv('http_proxy=');",
] as $snippet) {
    $why = '';
    try {
        ajax_snippets_readonly_check_code("<?php\n" . $snippet);
    } catch (\RuntimeException $e) {
        $why = $e->getMessage();
    }
    check('source refused: ' . $snippet, strpos($why, 'refused before running') !== false);
}
foreach ([
    "global \$wpdb; return \$wpdb->get_var(\"SELECT COUNT(*) FROM {\$wpdb->posts}\");",
    "return get_post_meta(1, 'link', true);", "return [class_exists('Redis'), extension_loaded('curl')];",
    "require_once ABSPATH . 'wp-admin/includes/plugin.php'; return count(get_plugins());",
    "return array_map(function (\$p) { return \$p->ID; }, get_posts());",
    "\$o = function_exists('wc_get_order') ? wc_get_order(1) : null; return \$o ? \$o->get_status() : null;",
    "return wp_list_pluck(get_users(['role' => 'administrator']), 'user_login');",
    "\$fh = fopen(ABSPATH . 'wp-load.php', 'r'); \$l = fgets(\$fh); fclose(\$fh); return \$l;",
] as $snippet) {
    $why = '';
    try {
        ajax_snippets_readonly_check_code("<?php\n" . $snippet);
    } catch (\RuntimeException $e) {
        $why = $e->getMessage();
    }
    check('source allowed: ' . $snippet . ($why ? " ($why)" : ''), $why === '');
}

// The REST route keeps the locks until the request ends; only the audit row and its cron event get through.
wp_clear_scheduled_hook('ajax_snippets_mcp_audit_flush');
$audit_before = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . ajax_snippets_mcp_audit_table());
ajax_snippets_readonly_run(function () { return 1; }, true);
update_option('ajax_snippets_ro_sealed', 'written');
$id = wp_insert_post(['post_title' => 'after the run', 'post_status' => 'publish']);
ajax_snippets_mcp_audit_record(['caller_kind' => 'admin', 'action' => 'execute_read_only', 'code' => 'ro check', 'status' => 'ok']);
$sealed = [
    db_option('ajax_snippets_ro_sealed'),
    posts_count() === $posts,
    wp_mail('nobody@example.com', 'after', 'body'),
    @file_put_contents($file, 'x'),
    (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . ajax_snippets_mcp_audit_table()) - $audit_before,
    strpos((string) db_option('cron'), 'ajax_snippets_mcp_audit_flush') !== false,
];
remove_filter('query', 'ajax_snippets_readonly_after_query', PHP_INT_MAX);
foreach (['pre_wp_mail' => 'ajax_snippets_readonly_refuse_mail', 'pre_http_request' => 'ajax_snippets_readonly_refuse_http',
    'filesystem_method' => 'ajax_snippets_readonly_fs_method', 'filesystem_method_file' => 'ajax_snippets_readonly_fs_file'] as $hook => $cb) {
    remove_filter($hook, $cb, PHP_INT_MAX);
}
ajax_snippets_readonly_io_unlock();
check('after the run: writes dropped, mail and files refused, audit row and cron kept', $sealed === [null, true, false, false, 1, true]);
$wpdb->query("DELETE FROM " . ajax_snippets_mcp_audit_table() . " WHERE code = 'ro check'");
@unlink($keep);

delete_option('ajax_snippets_ro_probe');
delete_option('ajax_snippets_ro_new');
delete_option('ajax_snippets_ro_sealed');
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
