<?php
/**
 * Check that a lost or daily heartbeat comes back on the next page load (includes/mcp/setup.php).
 * Use a throwaway install with the plugin active: the check changes its cron events.
 *
 *   php tests/heartbeat-check.php /path/to/wordpress
 */

if (empty($argv[1]) || !is_file($argv[1] . '/wp-load.php')) {
    fwrite(STDERR, "usage: php tests/heartbeat-check.php /path/to/wordpress\n");
    exit(2);
}
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require $argv[1] . '/wp-load.php';

$hook     = 'ajax_snippets_mcp_heartbeat';
$failures = 0;
function check($name, $ok)
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $failures += $ok ? 0 : 1;
}
/** What a fresh page load leaves behind: the hooks run in a new process, not in this one. */
function after_load($wp)
{
    $code = '$_SERVER["HTTP_HOST"] = ' . var_export($_SERVER['HTTP_HOST'], true) . '; require ' . var_export($wp . '/wp-load.php', true)
        . '; echo "\n" . json_encode([wp_get_schedule("ajax_snippets_mcp_heartbeat"), wp_next_scheduled("ajax_snippets_mcp_heartbeat")]);';
    $out = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code)));
    return json_decode(substr($out, (int) strrpos("\n" . $out, "\n")), true);
}

wp_clear_scheduled_hook($hook);
$first = after_load($argv[1]);
check('a missing heartbeat is scheduled hourly', $first && $first[0] === 'hourly');
$second = after_load($argv[1]);
check('an hourly heartbeat keeps its time', $second && $second[1] === $first[1]);

wp_cache_flush();
wp_clear_scheduled_hook($hook);
wp_schedule_event(time() + 50000, 'daily', $hook);
$daily = after_load($argv[1]);
check('a daily heartbeat becomes hourly', $daily && $daily[0] === 'hourly' && $daily[1] < time() + 3600);

echo $failures ? "{$failures} failed\n" : "all ok\n";
exit($failures ? 1 : 0);
