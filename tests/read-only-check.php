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
/** Runtime locks only: the snippets below write on purpose, which the source check would refuse first. */
function ro($code)
{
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
foreach (['COMMIT', 'SET autocommit = 1', 'LOCK TABLES wp_options WRITE', "SELECT 1 INTO OUTFILE '/tmp/x'",
    // Executable comments run as code on the server; plain comments must not hide a keyword.
    '/*!CREATE TABLE ajax_snippets_ro_t2 */ SELECT 1 AS x', '/*M!COMMIT */ SELECT 1', "SELECT 'x' INTO/**/OUTFILE '/tmp/x'",
    "SELECT 'x' INTO -- c\n OUTFILE '/tmp/x'", "SELECT '#' INTO OUTFILE '/tmp/x'",
    // A string opening a comment splits INTO from OUTFILE in the raw text (red-team round 3).
    "SELECT '/*', 1 INTO/**/OUTFILE '/tmp/x'", "SELECT '/*', 1 INTO/**/DUMPFILE '/tmp/x'",
    // SET STATEMENT ... FOR runs any statement (red-team round 2); only known SET forms pass.
    'SET STATEMENT max_statement_time=0 FOR COMMIT', 'SET @a = 1, autocommit = 1', 'SET completion_type = 2',
    'SET foreign_key_checks = 0'] as $sql) {
    $threw = false;
    try {
        ro("global \$wpdb; \$wpdb->query(" . var_export($sql, true) . ");");
    } catch (\RuntimeException $e) {
        $threw = true;
    }
    check("refused: $sql", $threw);
}
check('SET forms WordPress uses still pass', ro("global \$wpdb; return [\$wpdb->query('SET NAMES utf8mb4') !== false,"
    . " \$wpdb->query(\"SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'\") !== false, \$wpdb->query('SET @ro_x = 1') !== false];") === [true, true, true]);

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
// Imagick/GD write resized copies past the file:// wrapper (red-team round 3): no editor during a run.
check('no image editor in the run', is_wp_error(ro("return wp_get_image_editor(ABSPATH . 'wp-admin/images/w-logo-blue.png');")));
check('image editor back after the run', !is_wp_error(wp_get_image_editor(ABSPATH . 'wp-admin/images/w-logo-blue.png')));
$why = '';
try {
    ro("update_option('ajax_snippets_ro_probe', 'die'); wp_die('stop');");
} catch (\RuntimeException $e) {
    $why = $e->getMessage();
}
check('wp_die throws in the run and rolls back', strpos($why, 'wp_die()') !== false && db_option('ajax_snippets_ro_probe') === 'before');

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
    "remove_all_filters('query');",
    "global \$wp_filter; unset(\$wp_filter['query']);", "stream_wrapper_restore('file');", "mail('a@b.c', 's', 'b');",
    "\$c = curl_init();", "fsockopen('localhost', 25);", "use function exec as e; e('id');", "class_alias('PDO', 'P');",
    "tempnam('/tmp', 'x');", "register_shutdown_function(function () {});", "\$o = 'ReflectionFunction'; new \$o('exec');",
    "('ex' . 'ec')('id');", "ini_set('allow_url_include', '1');", "putenv('http_proxy=');",
    // Hooks run after our filters or after the rollback: a later shutdown write, a query rewritten to COMMIT.
    "add_action('shutdown', function () { update_option('blogname', 'x'); }, PHP_INT_MAX);",
    "add_action('shutdown', function () { update_option('cron', []); }, PHP_INT_MAX);",
    "add_filter('query', function (\$q) { return 'COMMIT'; }, PHP_INT_MAX);",
    "add_filter('pre_wp_mail', '__return_null', PHP_INT_MAX);",
    "\$GLOBALS['wp_' . 'filter']['query']->add_filter('query', 'strval', PHP_INT_MAX, 1);",
    "global \$wp_actions; \$h = new WP_Hook();", "\$n = 'wp_' . 'filter'; global \$\$n;",
    // Callback names built at runtime.
    "array_map('remove_' . 'all_filters', ['query']);", "array_map(implode('', ['remove_', 'all_filters']), ['query']);",
    "array_map('ex' . 'ec', ['id']);", "\$c = 'exec'; array_map(\$c, ['id']);", "usort(\$a, strrev('cexe'));",
    "array_map(array: ['id'], callback: 'ex' . 'ec');", "\$a = ['ex' . 'ec', ['id']]; array_map(...\$a);",
    "array_walk(\$x, [\$o, 'm' . 'x']);", "(new ArrayObject(['id']))->uasort('ex' . 'ec');",
    "preg_replace_callback_array(['/x/' => 'ex' . 'ec'], 'x');", "map_deep(['id'], 'ex' . 'ec');",
    // Red-team 2026-12-16: library code and code after the rollback (allow-list since then).
    "global \$k; \$k = new class { public function __destruct() { update_option('blogname', 'x'); } };",
    "\$e = wp_get_image_editor(ABSPATH . 'wp-admin/images/w-logo-blue.png'); \$e->save('/tmp/x.png');",
    "require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php'; \$m = new PHPMailer\\PHPMailer\\PHPMailer(true);",
    "global \$wpdb; \$wpdb->query('SELECT 1');", "\$o = wc_get_order(1); \$o->save();", "\$o = wc_get_order(1); \$o->issue_refund();",
    "global \$wpdb; \$wpdb->prefix = 'x';", "global \$wpdb; \$wpdb = null;", "\$o = new stdClass; \$o->a = 1;", "\$o->a++;",
    "function f() {}", "class X {}", "include '/tmp/x.php';", "require ABSPATH . 'wp-config.php';", "exit;",
    "unserialize('O:8:\"stdClass\":0:{}');", "maybe_unserialize('O:8:\"stdClass\":0:{}');", "apply_filters('the_content', 'x');",
    "do_action('init');", "update_option('blogname', 'x');", "wp_insert_post([]);", "file_put_contents('/tmp/x', 'x');",
    "\\Foo\\get_x();", "array_map('wp_get_image_editor', ['/x']);", "global \$phpmailer;", "\$f = 'get_option'; \$f('x');",
    "usort(\$a, 'ex' . 'ec');", "wc_get_container()->get('x');", "return \"\${'wpdb'}\";",
    // Imports rename refused names to allowed ones (2.17.1).
    "use function \\exec as get_option; get_option('id');", "use function exec as get_option; get_option('id');",
    "use PHPMailer\\PHPMailer\\PHPMailer as WP_Query; new WP_Query();", "use const PHP_VERSION as X;",
    // Reading names that include files or render (red-team round 3): closed list since 2.17.3.
    "wc_get_template('wp-mail.php', [], '', ABSPATH);", "wc_get_template_html('x.php');", "get_template_part('x');",
    "load_template(ABSPATH . 'wp-mail.php');", "get_header();", "get_plugin_data(ABSPATH . 'wp-mail.php');",
    "wc_get_gallery_image_html(5);", "is_admin();", "wp_is_mobile();", "get_search_form();",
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
    "return array_map('intval', array_filter(['1', '', '3']));", "\$a = [3, 1]; usort(\$a, fn (\$x, \$y) => \$x <=> \$y); return \$a;",
    "return array_map(null, [1], [2]);", "return array_filter([1, 2], static function (\$v) { return \$v > 1; });",
    "global \$wpdb; return \$wpdb->get_var('SELECT COUNT(*) FROM ' . \$wpdb->prefix . 'options');",
    // The kind of thing the pilot sends.
    "\$o = wc_get_order(1); return \$o ? [\$o->get_date_created() ? \$o->get_date_created()->date('Y-m-d') : null, \$o->get_meta('x')] : null;",
    "\$q = new WP_Query(['posts_per_page' => 1]); return [\$q->found_posts, \$q->have_posts()];",
    "return (new DateTime('now', new DateTimeZone('UTC')))->format('c');",
    "\$r = new ReflectionFunction('get_option'); return [\$r->getFileName(), \$r->getStartLine()];",
    "global \$wpdb; return \$wpdb->get_results(\$wpdb->prepare(\"SELECT * FROM {\$wpdb->options} WHERE option_name LIKE %s\", \$wpdb->esc_like('wc') . '%'));",
    "\$x = []; \$x['a'] = 1; \$x['b'] ??= 2; \$i = 0; \$i++; return [\$x, \$i, _get_cron_array() !== null, WC()->payment_gateways()];",
    "return array_map(fn (\$f) => basename(\$f), glob(WP_CONTENT_DIR . '/*.php'));",
    "\$n = 1; return array_map(function (\$x) use (\$n) { return \$x + \$n; }, [1, 2]);",
    "return [function_exists('wc_get_order'), is_callable('get_option')];",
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
// Executable comments hid a write from the after-request filter (red-team 2026-12-16).
$wpdb->query("/*!INSERT INTO {$wpdb->options} (option_name, option_value, autoload) */ SELECT 'ajax_snippets_ro_sealed2', 'x', 'off'");
$wpdb->query("/*!UPDATE {$wpdb->options} SET option_value = 'hacked' WHERE option_name = */ (SELECT 'ajax_snippets_ro_probe')");
$wpdb->query("SET STATEMENT max_statement_time=0 FOR INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('ajax_snippets_ro_sealed3', 'x', 'off')");
$sealed_comment = [db_option('ajax_snippets_ro_sealed2') ?? db_option('ajax_snippets_ro_sealed3'), db_option('ajax_snippets_ro_probe')];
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
check('after the run: writes in executable comments dropped', $sealed_comment[0] === null && $sealed_comment[1] !== 'hacked');
$wpdb->query("DELETE FROM " . ajax_snippets_mcp_audit_table() . " WHERE code = 'ro check'");
@unlink($keep);

// exit in library code ends the request past every finally (red-team round 3): the call still gets
// its audit row, and the run's writes are rolled back first. Needs its own process.
$probe = db_option('ajax_snippets_ro_probe');
$child = sys_get_temp_dir() . '/ajax-snippets-ro-exit.php';
file_put_contents($child, '<?php $_SERVER["HTTP_HOST"] = "localhost"; require ' . var_export($argv[1] . '/wp-load.php', true) . ';'
    . ' ajax_snippets_mcp_with_runner(new WP_REST_Request("POST", "/x"), "execute_read_only", "ro exit check", function () {'
    . ' return ajax_snippets_readonly_run(function () { update_option("ajax_snippets_ro_probe", "exit"); exit; }, true); });');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child) . ' 2>&1', $child_out);
unlink($child);
$row = $wpdb->get_row("SELECT status, error_type FROM " . ajax_snippets_mcp_audit_table() . " WHERE code = 'ro exit check'", ARRAY_A);
check('exit inside a run: audit row kept, write rolled back ' . implode(' ', $child_out),
    $row === ['status' => 'error', 'error_type' => 'exit'] && db_option('ajax_snippets_ro_probe') === $probe);
$wpdb->query("DELETE FROM " . ajax_snippets_mcp_audit_table() . " WHERE code = 'ro exit check'");

delete_option('ajax_snippets_ro_probe');
delete_option('ajax_snippets_ro_new');
delete_option('ajax_snippets_ro_sealed');
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
