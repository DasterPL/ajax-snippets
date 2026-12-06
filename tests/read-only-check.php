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

delete_option('ajax_snippets_ro_probe');
delete_option('ajax_snippets_ro_new');
echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit($failures ? 1 : 0);
