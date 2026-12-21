<?php
/**
 * Check for site-bound request signatures. Run: php tests/bound-signature-check.php
 * Run again with REQUIRE_BOUND=1 in the environment for the strict mode.
 * Stubs the WordPress pieces the verifier touches; needs only ext-sodium.
 *
 * With a fixture file as the first argument it verifies requests signed by the
 * bridge instead (see the bridge repo), proving both sides build the same payload.
 */

define('ABSPATH', __DIR__ . '/');
const AJAX_SNIPPETS_MCP_OPT_FP         = 'ajax_snippets_mcp_fp';
const AJAX_SNIPPETS_MCP_OPT_ADMIN_KEYS = 'ajax_snippets_mcp_admin_keys';
const AJAX_SNIPPETS_MCP_OPT_READ_ONLY_KEYS = 'ajax_snippets_mcp_read_only_keys';
const AJAX_SNIPPETS_MCP_REST_NS        = 'ajax-snippets/v1';
const AJAX_SNIPPETS_MCP_OPT_SECRET_KEY = 'ajax_snippets_mcp_secret_key';
const AJAX_SNIPPETS_MCP_MAX_SKEW       = 60;
const AJAX_SNIPPETS_MCP_NONCE_TTL      = 300;
if (getenv('REQUIRE_BOUND') === '1') {
    define('AJAX_SNIPPETS_MCP_REQUIRE_BOUND_SIG', true);
}

$GLOBALS['options'] = [];
function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function ajax_snippets_mcp_nonce_table() { return 'nonces'; }

class WP_REST_Request
{
    public $headers = [];
    public $body = '';
    public $method = 'POST';
    public $route = '/ajax-snippets/v1/execute';
    public function get_header($name) { return $this->headers[$name] ?? null; }
    public function get_body() { return $this->body; }
    public function get_method() { return $this->method; }
    public function get_route() { return $this->route; }
}

// Nonce store: first use of a nonce inserts (1), a repeat is ignored (0).
$GLOBALS['wpdb'] = new class {
    public $last_error = '';
    private $seen = [];
    public function prepare($sql, ...$args) { return ['sql' => $sql, 'args' => $args]; }
    public function query($q)
    {
        if (strpos($q['sql'], 'INSERT') !== 0) { return 0; }
        $key = bin2hex($q['args'][0]);
        if (isset($this->seen[$key])) { return 0; }
        $this->seen[$key] = true;
        return 1;
    }
};

require dirname(__DIR__) . '/includes/mcp/keys.php';

$strict = defined('AJAX_SNIPPETS_MCP_REQUIRE_BOUND_SIG');
$failed = false;
function expect_result($label, WP_REST_Request $req, $shouldPass)
{
    global $failed;
    try {
        ajax_snippets_mcp_verify_admin_request($req);
        $passed = true;
        $why = '';
    } catch (\Throwable $e) {
        $passed = false;
        $why = ' (' . $e->getMessage() . ')';
    }
    $ok = $passed === $shouldPass;
    if (!$ok) { $failed = true; }
    echo ($ok ? 'ok: ' : 'FAIL: ') . $label . ' -> ' . ($passed ? 'accepted' : 'refused') . $why . "\n";
}

$siteA = str_repeat('a', 64);
$siteB = str_repeat('b', 64);

if (isset($argv[1])) {
    // Requests signed by the bridge.
    $fx = json_decode(file_get_contents($argv[1]), true);
    $GLOBALS['options'][AJAX_SNIPPETS_MCP_OPT_ADMIN_KEYS] = json_encode([$fx['admin']]);
    foreach ($fx['requests'] as $r) {
        $GLOBALS['options'][AJAX_SNIPPETS_MCP_OPT_FP] = $r['site_fp'];
        $req = new WP_REST_Request();
        $req->headers = $r['headers'];
        $req->body = $r['body'];
        $req->method = $r['method'];
        $req->route = $r['route'];
        expect_result('bridge: ' . $r['label'], $req, $strict ? $r['pass_strict'] : $r['pass']);
    }
    echo $failed ? "CHECKS FAILED\n" : "all checks passed\n";
    exit($failed ? 1 : 0);
}

// Self-contained: an admin key signs requests the way the bridge does.
$kp = sodium_crypto_sign_keypair();
$sk = sodium_crypto_sign_secretkey($kp);
$pk = sodium_crypto_sign_publickey($kp);
$adminFp = hash('sha256', $pk);
$GLOBALS['options'][AJAX_SNIPPETS_MCP_OPT_ADMIN_KEYS] = json_encode([
    ['fp' => $adminFp, 'pubkey' => base64_encode($pk), 'label' => 'test'],
]);

function signed_request($sk, $adminFp, $aud, $sendAudHeader = true)
{
    $req = new WP_REST_Request();
    $req->body = '{"code":"<?php echo 1;"}';
    $ts = (string) time();
    $nonce = base64_encode(random_bytes(16));
    $payload = "POST\n/ajax-snippets/v1/execute\n{$ts}\n{$nonce}\n" . hash('sha256', $req->body);
    if ($aud !== null) { $payload .= "\n" . $aud; }
    $req->headers = [
        'x_auth_fp'        => $adminFp,
        'x_auth_timestamp' => $ts,
        'x_auth_nonce'     => $nonce,
        'x_auth_signature' => base64_encode(sodium_crypto_sign_detached($payload, $sk)),
    ];
    if ($aud !== null && $sendAudHeader) { $req->headers['x_auth_aud'] = $aud; }
    return $req;
}

$GLOBALS['options'][AJAX_SNIPPETS_MCP_OPT_FP] = $siteA;

expect_result('bound request for this site', signed_request($sk, $adminFp, $siteA), true);

$forB = signed_request($sk, $adminFp, $siteB);
expect_result('bound request for another site, replayed here', $forB, false);

$stripped = signed_request($sk, $adminFp, $siteB, false);
expect_result('same request with the audience header removed', $stripped, false);

$relabelled = signed_request($sk, $adminFp, $siteB);
$relabelled->headers['x_auth_aud'] = $siteA;
expect_result('same request with the audience header rewritten to this site', $relabelled, false);

$once = signed_request($sk, $adminFp, $siteA);
expect_result('bound request, first delivery', $once, true);
expect_result('bound request, second delivery (replay on the same site)', $once, false);

expect_result('unbound request from an older bridge', signed_request($sk, $adminFp, null), !$strict);

// A read-only key: same signature check, but only the read routes.
$entry = ['fp' => $adminFp, 'pubkey' => base64_encode($pk), 'label' => 'test'];
$expectRoutes = function ($label, array $allowed) use ($sk, $adminFp, $siteA) {
    global $failed;
    $admin = ajax_snippets_mcp_verify_admin_request(signed_request($sk, $adminFp, $siteA));
    foreach (['execute-read-only', 'fs/list', 'fs/read', 'fs/grep', 'execute', 'batch/init', 'batch/next',
              'batch/status', 'fs/write', 'fs/edit', 'FS/READ', 'added-later'] as $r) {
        $may = ajax_snippets_mcp_key_may_call($admin, '/ajax-snippets/v1/' . $r);
        $ok = $may === ($allowed === ['*'] || in_array($r, $allowed, true));
        if (!$ok) { $failed = true; }
        echo ($ok ? 'ok: ' : 'FAIL: ') . "{$label}: {$r} -> " . ($may ? 'allowed' : 'refused') . "\n";
    }
};
$reads = ['execute-read-only', 'fs/list', 'fs/read', 'fs/grep'];
$expectRoutes('full key', ['*']);
$GLOBALS['options'][AJAX_SNIPPETS_MCP_OPT_READ_ONLY_KEYS] = json_encode([$entry]);
$expectRoutes('key in both lists', $reads);
$GLOBALS['options'][AJAX_SNIPPETS_MCP_OPT_ADMIN_KEYS] = '[]';
$expectRoutes('read-only key', $reads);

$GLOBALS['options'][AJAX_SNIPPETS_MCP_OPT_FP] = '';
expect_result('bound request when the site has no identity yet', signed_request($sk, $adminFp, $siteA), false);

echo $failed ? "CHECKS FAILED\n" : "all checks passed\n";
exit($failed ? 1 : 0);
