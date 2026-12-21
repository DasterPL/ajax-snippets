<?php

defined('ABSPATH') || exit;

/**
 * Ed25519 keypair management for the plugin's MCP identity, plus signed-request
 * verification. PHP's libsodium gives us everything we need; no extra deps.
 *
 * Layout in wp_options:
 *   ajax_snippets_mcp_secret_key   base64(seed, 32B)     ← sensitive, autoload=no
 *   ajax_snippets_mcp_pubkey       base64(pubkey, 32B)
 *   ajax_snippets_mcp_fp           sha256(pubkey) hex
 *   ajax_snippets_mcp_admin_keys         JSON list of admin pubkeys (cached from registry)
 *   ajax_snippets_mcp_read_only_keys     the same for keys accepted on read routes only
 *   ajax_snippets_mcp_admin_keys_version monotonic integer from registry
 *   ajax_snippets_mcp_origin_host_hash   sha256(canonical home host) at key-generation time.
 *     Stored as hex — NOT a URL — so WP staging search-replace never rewrites it.
 *     Used to detect clones / domain migration even after URL substitution.
 *
 * The secret key is never autoloaded and never exposed via REST or admin UI.
 */

/**
 * Best-effort zeroing of sensitive material. Some hosts ship without the
 * sodium extension (only sodium_compat in userland), where sodium_memzero
 * either is missing or throws SodiumException because it cannot wipe a
 * PHP string in place. Fall back to overwriting + nulling.
 */
function ajax_snippets_mcp_memzero(&$var)
{
    if (extension_loaded('sodium') && function_exists('sodium_memzero')) {
        try { sodium_memzero($var); return; } catch (\Throwable $e) {}
    }
    if (is_string($var)) { $var = str_repeat("\0", strlen($var)); }
    $var = null;
}

function ajax_snippets_mcp_has_keypair()
{
    return (string) get_option(AJAX_SNIPPETS_MCP_OPT_SECRET_KEY, '') !== '';
}

/**
 * The site's own home address: WP_HOME, else the raw `home` row — never
 * home_url() or get_option('home'). WPML with a domain per language rewrites
 * both per request (it hooks `home_url` and `pre_option_home`), so on an
 * alias domain they report the alias. The MCP
 * identity is tied to the site, not to the domain a request came in on: with
 * home_url() every hit on an alias looked like a clone and wiped the keypair.
 * A real clone still differs here — cloning rewrites the `home` row or WP_HOME.
 */
function ajax_snippets_mcp_canonical_home()
{
    static $cache = [];
    $blog = get_current_blog_id();
    if (!isset($cache[$blog])) {
        if (defined('WP_HOME')) {
            $home = (string) WP_HOME;
        } else {
            global $wpdb;
            $home = (string) $wpdb->get_var(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'home' LIMIT 1"
            );
        }
        if ($home === '') {
            return ''; // failed read — callers treat it as "host unknown"; don't memoize it
        }
        $cache[$blog] = untrailingslashit($home);
    }
    return $cache[$blog];
}

function ajax_snippets_mcp_canonical_host()
{
    return strtolower((string) wp_parse_url(ajax_snippets_mcp_canonical_home(), PHP_URL_HOST));
}

/**
 * canonical_home() in the shape home_url('/') has: trailing slash, and https
 * whenever the current request is https (same rule as get_home_url()), so a
 * site whose `home` row still says http:// keeps registering under https://.
 * Empty when the home address could not be read.
 */
function ajax_snippets_mcp_canonical_home_url()
{
    $home = ajax_snippets_mcp_canonical_home();
    if ($home === '') {
        return '';
    }
    $scheme = is_ssl() ? 'https' : wp_parse_url($home, PHP_URL_SCHEME);
    return trailingslashit(set_url_scheme($home, $scheme));
}

/**
 * Record which host the current keypair belongs to (compared later by
 * ajax_snippets_mcp_keypair_matches_current_host()). An unknown host is not
 * recorded — the tick/heartbeat backfill stamps it on a later request.
 */
function ajax_snippets_mcp_stamp_origin_host()
{
    $host = ajax_snippets_mcp_canonical_host();
    if ($host !== '') {
        update_option(AJAX_SNIPPETS_MCP_OPT_ORIGIN_HOST_HASH, hash('sha256', $host), false);
    }
}

/**
 * Check whether the current keypair was generated on this host.
 *
 * Returns true  — hashes match (same host, keypair is local)
 *         false — hashes differ (domain changed or staging clone)
 *         null  — no hash stored yet (pre-fix install; caller decides fallback)
 *
 * Using sha256(host) instead of the raw URL means WordPress staging
 * search-replace scripts cannot mask a domain change by rewriting option values.
 */
function ajax_snippets_mcp_keypair_matches_current_host()
{
    $stored = (string) get_option(AJAX_SNIPPETS_MCP_OPT_ORIGIN_HOST_HASH, '');
    if ($stored === '') {
        return null;
    }
    $host = ajax_snippets_mcp_canonical_host();
    if ($host === '') {
        // Host unknown (the `home` read failed) — that is no evidence of a
        // clone, and a mismatch here wipes the keypair.
        return true;
    }
    return $stored === hash('sha256', $host);
}

/**
 * Wipe the keypair and all derived state so a fresh keypair can be generated.
 * Does NOT delete auto-register bookkeeping options — callers that need to
 * reset those (tick, manual snippet) do so themselves.
 */
function ajax_snippets_mcp_wipe_keypair()
{
    delete_option(AJAX_SNIPPETS_MCP_OPT_SECRET_KEY);
    delete_option(AJAX_SNIPPETS_MCP_OPT_PUBKEY);
    delete_option(AJAX_SNIPPETS_MCP_OPT_FP);
    delete_option(AJAX_SNIPPETS_MCP_OPT_ADMIN_KEYS);
    delete_option(AJAX_SNIPPETS_MCP_OPT_READ_ONLY_KEYS);
    delete_option(AJAX_SNIPPETS_MCP_OPT_KEYS_VERSION);
    delete_option(AJAX_SNIPPETS_MCP_OPT_KEYS_UPDATED);
    delete_option(AJAX_SNIPPETS_MCP_OPT_REGISTERED_URL);
    delete_option(AJAX_SNIPPETS_MCP_OPT_ORIGIN_HOST_HASH);
    update_option(AJAX_SNIPPETS_MCP_OPT_STATUS, 'unregistered', true);
}

/**
 * Generate and persist a new Ed25519 keypair. Returns [fp, pubkey_b64].
 * Refuses to overwrite an existing pair — rotation goes through a dedicated
 * UI action.
 */
function ajax_snippets_mcp_generate_keypair()
{
    if (ajax_snippets_mcp_has_keypair()) {
        throw new \RuntimeException('Keypair already exists. Rotate via dedicated action.');
    }
    $kp     = sodium_crypto_sign_keypair();
    $sk     = sodium_crypto_sign_secretkey($kp);
    $pk     = sodium_crypto_sign_publickey($kp);
    // The raw 32-byte seed is enough to derive the full keypair; that's what
    // the bridge stores too. We persist the seed only.
    $seed   = substr($sk, 0, SODIUM_CRYPTO_SIGN_SEEDBYTES);
    $fp     = hash('sha256', $pk);

    // autoload=no so the secret isn't loaded on every page request.
    update_option(AJAX_SNIPPETS_MCP_OPT_SECRET_KEY, base64_encode($seed), false);
    update_option(AJAX_SNIPPETS_MCP_OPT_PUBKEY,     base64_encode($pk),   true);
    update_option(AJAX_SNIPPETS_MCP_OPT_FP,         $fp,                  true);
    update_option(AJAX_SNIPPETS_MCP_OPT_STATUS,     'unregistered',       true);

    ajax_snippets_mcp_memzero($sk);
    update_option(AJAX_SNIPPETS_MCP_OPT_REGISTERED_URL, ajax_snippets_mcp_canonical_home_url(), false);
    ajax_snippets_mcp_stamp_origin_host();

    return ['fp' => $fp, 'pubkey_b64' => base64_encode($pk)];
}

/**
 * Returns the full 64-byte secret key reconstructed from the seed in wp_options.
 * Caller must ajax_snippets_mcp_memzero() the returned string after use.
 */
function ajax_snippets_mcp_load_secret_key()
{
    $seedB64 = (string) get_option(AJAX_SNIPPETS_MCP_OPT_SECRET_KEY, '');
    if ($seedB64 === '') {
        throw new \RuntimeException('No MCP keypair configured.');
    }
    $seed = base64_decode($seedB64, true);
    if ($seed === false || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
        throw new \RuntimeException('MCP secret key is corrupt.');
    }
    $kp = sodium_crypto_sign_seed_keypair($seed);
    $sk = sodium_crypto_sign_secretkey($kp);
    ajax_snippets_mcp_memzero($seed);
    return $sk;
}

/**
 * Sign the canonical payload that the registry verifier reconstructs.
 *
 * Shared with bridge/src/crypto.ts:signRequest — keep the format in lock-step.
 *
 * @return array{timestamp:int, nonce_b64:string, signature_b64:string}
 */
function ajax_snippets_mcp_sign_request($method, $path, $body)
{
    $timestamp = time();
    $nonce     = random_bytes(16);
    $nonceB64  = base64_encode($nonce);
    $bodyHash  = hash('sha256', $body);
    $payload   = $method . "\n" . $path . "\n" . $timestamp . "\n" . $nonceB64 . "\n" . $bodyHash;

    $sk  = ajax_snippets_mcp_load_secret_key();
    try {
        $sig = sodium_crypto_sign_detached($payload, $sk);
    } finally {
        ajax_snippets_mcp_memzero($sk);
    }

    return [
        'timestamp'     => $timestamp,
        'nonce_b64'     => $nonceB64,
        'signature_b64' => base64_encode($sig),
    ];
}

/**
 * Verify a signed incoming request against the cached admin pubkey list.
 * Returns the matched admin entry (with fp, label, read_only) on success, throws on failure.
 *
 * @throws \RuntimeException
 */
function ajax_snippets_mcp_verify_admin_request(WP_REST_Request $request)
{
    $fp        = (string) $request->get_header('x_auth_fp');
    $ts        = (string) $request->get_header('x_auth_timestamp');
    $nonceB64  = (string) $request->get_header('x_auth_nonce');
    $sigB64    = (string) $request->get_header('x_auth_signature');

    if ($fp === '' || $ts === '' || $nonceB64 === '' || $sigB64 === '') {
        throw new \RuntimeException('Missing X-Auth-* header.');
    }
    if (!ctype_xdigit($fp) || strlen($fp) !== 64) {
        throw new \RuntimeException('Bad X-Auth-Fp.');
    }
    if (!ctype_digit($ts)) {
        throw new \RuntimeException('Bad X-Auth-Timestamp.');
    }
    $ts = (int) $ts;
    if (abs(time() - $ts) > AJAX_SNIPPETS_MCP_MAX_SKEW) {
        throw new \RuntimeException('Stale timestamp.');
    }

    $nonce = base64_decode($nonceB64, true);
    if ($nonce === false || strlen($nonce) !== 16) {
        throw new \RuntimeException('Bad nonce.');
    }
    $sig = base64_decode($sigB64, true);
    if ($sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
        throw new \RuntimeException('Bad signature encoding.');
    }

    $admin = ajax_snippets_mcp_find_admin_pubkey($fp);
    if ($admin === null) {
        throw new \RuntimeException('Unknown admin fp. Has the registry approved this device?');
    }

    $pubkey = base64_decode($admin['pubkey'], true);
    if ($pubkey === false || strlen($pubkey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
        throw new \RuntimeException('Cached admin pubkey is corrupt.');
    }

    $bodyHash = hash('sha256', (string) $request->get_body());
    $payload  = $request->get_method() . "\n" . $request->get_route() . "\n"
              . $ts . "\n" . $nonceB64 . "\n" . $bodyHash;

    // A bound request names, inside the signature, the site it is meant for.
    // Without that, a request seen on one site verifies on every site trusting
    // the same key. Unbound requests stay accepted while older bridges exist;
    // define AJAX_SNIPPETS_MCP_REQUIRE_BOUND_SIG in wp-config.php to refuse them.
    $aud = strtolower((string) $request->get_header('x_auth_aud'));
    if ($aud !== '') {
        $ownFp = strtolower((string) get_option(AJAX_SNIPPETS_MCP_OPT_FP, ''));
        if ($ownFp === '' || !hash_equals($ownFp, $aud)) {
            throw new \RuntimeException(
                'Request is addressed to a different site. If this site re-registered recently, run sync_site and retry.'
            );
        }
        $payload .= "\n" . $aud;
    } elseif (defined('AJAX_SNIPPETS_MCP_REQUIRE_BOUND_SIG') && AJAX_SNIPPETS_MCP_REQUIRE_BOUND_SIG) {
        throw new \RuntimeException('Unbound request refused. Update the MCP bridge.');
    }

    if (!sodium_crypto_sign_verify_detached($sig, $payload, $pubkey)) {
        throw new \RuntimeException('Signature does not verify.');
    }

    if (!ajax_snippets_mcp_consume_nonce($nonce, $ts + AJAX_SNIPPETS_MCP_NONCE_TTL)) {
        throw new \RuntimeException('Replay detected.');
    }

    return $admin;
}

function ajax_snippets_mcp_find_admin_pubkey($fp)
{
    // Read-only keys first: a key found in both lists gets the smaller right.
    foreach ([true, false] as $readOnly) {
        foreach (ajax_snippets_mcp_get_cached_admin_keys($readOnly) as $k) {
            if (isset($k['fp']) && strtolower($k['fp']) === strtolower($fp)) {
                return ['read_only' => $readOnly] + $k;
            }
        }
    }
    return null;
}

/**
 * Whether a verified key may call this route. A read-only key gets the listed
 * routes and nothing else, so a route added later is closed to it.
 */
function ajax_snippets_mcp_key_may_call(array $admin, $route)
{
    return empty($admin['read_only']) || in_array($route, [
        '/' . AJAX_SNIPPETS_MCP_REST_NS . '/execute-read-only',
        '/' . AJAX_SNIPPETS_MCP_REST_NS . '/fs/list',
        '/' . AJAX_SNIPPETS_MCP_REST_NS . '/fs/read',
        '/' . AJAX_SNIPPETS_MCP_REST_NS . '/fs/grep',
    ], true);
}

/**
 * @return list<array{fp:string,pubkey:string,label:?string}>
 */
function ajax_snippets_mcp_get_cached_admin_keys($readOnly = false)
{
    $raw = get_option($readOnly ? AJAX_SNIPPETS_MCP_OPT_READ_ONLY_KEYS : AJAX_SNIPPETS_MCP_OPT_ADMIN_KEYS, '[]');
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? array_values($decoded) : [];
}

function ajax_snippets_mcp_store_admin_keys(array $keys, array $readOnlyKeys, $version)
{
    // autoload=no: these are only read inside the REST permission_callback, so
    // they should not be loaded into memory on every front-end page request.
    update_option(AJAX_SNIPPETS_MCP_OPT_ADMIN_KEYS, wp_json_encode($keys), false);
    update_option(AJAX_SNIPPETS_MCP_OPT_READ_ONLY_KEYS, wp_json_encode($readOnlyKeys), false);
    update_option(AJAX_SNIPPETS_MCP_OPT_KEYS_VERSION, (int) $version, false);
    update_option(AJAX_SNIPPETS_MCP_OPT_KEYS_UPDATED, time(), false);
}

function ajax_snippets_mcp_consume_nonce($nonce, $expiresAt)
{
    global $wpdb;
    $table = ajax_snippets_mcp_nonce_table();

    if (random_int(0, 99) === 0) {
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE expires_at < %d", time()));
    }

    $ok = $wpdb->query(
        $wpdb->prepare(
            "INSERT IGNORE INTO {$table} (nonce, expires_at) VALUES (%s, %d)",
            $nonce,
            $expiresAt
        )
    );
    // false = the query failed (missing table, read-only DB…), which is not a
    // replay. Reporting it as one sent us chasing a non-existent attack while
    // every call to the site failed. Runs after signature verification, so the
    // caller is an authenticated admin and may see the DB error.
    if ($ok === false) {
        throw new \RuntimeException(sprintf(
            'Nonce store write failed (table %s): %s',
            $table,
            $wpdb->last_error !== '' ? $wpdb->last_error : 'unknown database error'
        ));
    }
    return $ok === 1;
}
