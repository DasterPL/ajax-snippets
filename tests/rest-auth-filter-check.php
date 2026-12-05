<?php
/**
 * Regression check for the REST auth-error filter. Run: php tests/rest-auth-filter-check.php
 * Stubs the few WordPress functions the filter touches; no WordPress needed.
 */

define('ABSPATH', __DIR__ . '/');
define('AJAX_SNIPPETS_DIR', dirname(__DIR__) . '/');

class WP_Error
{
    private $code;
    public function __construct($code) { $this->code = $code; }
    public function get_error_code() { return $this->code; }
}
function add_action() {}
function add_filter() {}
function wp_unslash($v) { return $v; }
function wp_parse_url($u) { return parse_url($u); }
function rest_get_url_prefix() { return 'wp-json'; }
function is_wp_error($v) { return $v instanceof WP_Error; }
function ajax_snippets_mcp_is_enabled() { return $GLOBALS['mcp_enabled']; }

require dirname(__DIR__) . '/includes/mcp/rest-routes.php';

function check($label, $uri, $queryVar, $result, $expectCleared, $headers = false, $enabled = true)
{
    $_SERVER = ['REQUEST_URI' => $uri];
    if ($headers) {
        $_SERVER['HTTP_X_AUTH_FP'] = 'x';
        $_SERVER['HTTP_X_AUTH_SIGNATURE'] = 'x';
    }
    $GLOBALS['mcp_enabled'] = $enabled;
    $GLOBALS['wp'] = (object) ['query_vars' => $queryVar === null ? [] : ['rest_route' => $queryVar]];
    $out = ajax_snippets_mcp_suppress_wp_rest_auth_for_our_routes($result);
    $cleared = ($out === null);
    if ($cleared !== $expectCleared) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "ok: {$label}\n";
}

$appPw  = new WP_Error('invalid_username');
$cookie = new WP_Error('rest_cookie_invalid_nonce');
$sync   = '/wp-json/ajax-snippets/v1/sync';

// Behaviour that must keep working (staging Basic Auth in front of the site).
check('sync: app-password error cleared', $sync, '/ajax-snippets/v1/sync', $appPw, true);
check('sync: cleared when core has no query var yet', $sync, null, $appPw, true);
check('signed route: cleared with signature headers', '/wp-json/ajax-snippets/v1/execute', '/ajax-snippets/v1/execute', $appPw, true, true);

// Behaviour that must hold.
check('route core will run differs from URL: kept', $sync, '/wp/v2/users', $appPw, false);
check('sync: cookie nonce error kept', $sync, '/ajax-snippets/v1/sync', $cookie, false);
check('signed route: cookie nonce error kept', '/wp-json/ajax-snippets/v1/execute', '/ajax-snippets/v1/execute', $cookie, false, true);
check('signed route without headers: kept', '/wp-json/ajax-snippets/v1/execute', '/ajax-snippets/v1/execute', $appPw, false);
check('signed route with MCP disabled: kept', '/wp-json/ajax-snippets/v1/execute', '/ajax-snippets/v1/execute', $appPw, false, true, false);
check('foreign route: kept', '/wp-json/wp/v2/users', '/wp/v2/users', $appPw, false);

echo "all checks passed\n";
