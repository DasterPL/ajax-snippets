<?php

defined('ABSPATH') || exit;

/**
 * PHP's own I/O during a read-only run (read-only.php covers the database,
 * wp_mail, WP HTTP and WP_Filesystem).
 *
 * At runtime, for every piece of code the run reaches (the snippet and any
 * WordPress, theme or plugin code it calls):
 *   - the file:// wrapper is swapped for one that reads but never writes,
 *     creates, renames, deletes or changes metadata (fopen w/a/x/c/+,
 *     file_put_contents, unlink, rename, mkdir, touch, chmod, copy, ...);
 *   - the network stream wrappers (http, https, ftp, ftps, data, expect, ssh2)
 *     are unregistered, so file_get_contents('https://...') fails;
 *   - libcurl is pointed at a closed local proxy through the environment, so
 *     plugin SDKs that call curl directly (payment gateways) cannot connect.
 *     putenv() lasts for the request only.
 *     shortcut: code that sets CURLOPT_PROXY itself, or a host that disables
 *     putenv(), still reaches the network through curl.
 *
 * Before the run, on the snippet's own source (ajax_snippets_readonly_check_code):
 * what the runtime cannot stop — processes, sockets, mail(), curl, other DB
 * connections and their raw handle, tempnam/tmpfile/symlink, stream wrapper
 * and ini changes, removing hooks — plus every way of calling a function whose
 * name is not written out (variable calls, call_user_func, Reflection,
 * dynamic member names, eval, backticks).
 * shortcut: a denylist, not a sandbox. A callback-taking builtin given a name
 * assembled at runtime (array_map('ex' . 'ec', ...)) gets past it; the runtime
 * locks above still hold for files, the database, WP mail/HTTP and curl.
 */

if (!class_exists('Ajax_Snippets_ReadOnly_File_Stream')) {
    /** file:// that reads like the native wrapper and refuses every write. */
    class Ajax_Snippets_ReadOnly_File_Stream
    {
        /** @var resource|null set by PHP */
        public $context;
        /** @var resource|null */
        private $handle;
        /** @var string[] refused paths, for the caller to report */
        public static $refused = [];

        /** Run $fn with the native file:// wrapper, then put this one back. */
        private static function native(callable $fn)
        {
            stream_wrapper_restore('file');
            try {
                return $fn();
            } finally {
                stream_wrapper_unregister('file');
                stream_wrapper_register('file', __CLASS__);
            }
        }

        private static function refuse($what, $path)
        {
            self::$refused[] = $what . ' ' . $path;
            return false;
        }

        public function stream_open($path, $mode, $options, &$opened_path)
        {
            if (strpbrk($mode, 'waxc+') !== false) {
                return self::refuse('write', $path);
            }
            $use_path = (bool) ($options & STREAM_USE_PATH);
            $ctx = $this->context;
            $this->handle = self::native(function () use ($path, $mode, $use_path, $ctx, $options) {
                $quiet = !($options & STREAM_REPORT_ERRORS);
                if ($ctx) {
                    return $quiet ? @fopen($path, $mode, $use_path, $ctx) : fopen($path, $mode, $use_path, $ctx);
                }
                return $quiet ? @fopen($path, $mode, $use_path) : fopen($path, $mode, $use_path);
            });
            return (bool) $this->handle;
        }

        public function stream_read($count) { return fread($this->handle, $count); }
        public function stream_write($data) { return 0; }
        public function stream_eof() { return feof($this->handle); }
        public function stream_tell() { return ftell($this->handle); }
        public function stream_seek($offset, $whence) { return fseek($this->handle, $offset, $whence) === 0; }
        public function stream_stat() { return fstat($this->handle); }
        public function stream_flush() { return true; }
        public function stream_truncate($size) { return false; }
        public function stream_lock($operation) { return $operation ? flock($this->handle, $operation) : true; }
        public function stream_cast($as) { return $this->handle ?: false; }

        public function stream_close()
        {
            if ($this->handle) {
                fclose($this->handle);
            }
        }

        public function stream_set_option($option, $arg1, $arg2)
        {
            switch ($option) {
                case STREAM_OPTION_BLOCKING:
                    return stream_set_blocking($this->handle, (bool) $arg1);
                case STREAM_OPTION_READ_TIMEOUT:
                    return stream_set_timeout($this->handle, $arg1, $arg2);
                default:
                    return false;
            }
        }

        public function url_stat($path, $flags)
        {
            return self::native(function () use ($path, $flags) {
                $fn = ($flags & STREAM_URL_STAT_LINK) ? 'lstat' : 'stat';
                // A missing file is an ordinary answer for file_exists() & co.
                return ($flags & STREAM_URL_STAT_QUIET) || !file_exists($path) ? @$fn($path) : $fn($path);
            });
        }

        public function dir_opendir($path, $options)
        {
            $ctx = $this->context;
            $this->handle = self::native(function () use ($path, $ctx) {
                return $ctx ? @opendir($path, $ctx) : @opendir($path);
            });
            return (bool) $this->handle;
        }

        public function dir_readdir() { return readdir($this->handle); }
        public function dir_rewinddir() { rewinddir($this->handle); return true; }
        public function dir_closedir() { closedir($this->handle); return true; }

        public function unlink($path) { return self::refuse('unlink', $path); }
        public function rename($from, $to) { return self::refuse('rename', $from . ' -> ' . $to); }
        public function mkdir($path, $mode, $options) { return self::refuse('mkdir', $path); }
        public function rmdir($path, $options) { return self::refuse('rmdir', $path); }
        public function stream_metadata($path, $option, $value) { return self::refuse('metadata', $path); }
    }
}

if (!function_exists('ajax_snippets_readonly_io_lock')) {
    function ajax_snippets_readonly_io_lock()
    {
        if (isset($GLOBALS['ajax_snippets_readonly_io'])) {
            return;
        }
        $network = ['http', 'https', 'ftp', 'ftps', 'data', 'expect', 'ssh2.shell', 'ssh2.exec', 'ssh2.tunnel', 'ssh2.scp', 'ssh2.sftp'];
        $removed = [];
        foreach (array_intersect($network, stream_get_wrappers()) as $w) {
            if (@stream_wrapper_unregister($w)) {
                $removed[] = $w;
            }
        }
        $env = [];
        if (function_exists('putenv')) {
            // Port 9 (discard) on loopback: nothing listens, curl fails at once. Lower-case
            // http_proxy is the one libcurl reads for http (the upper-case one is ignored).
            $proxy = 'http://127.0.0.1:9';
            foreach (['http_proxy' => $proxy, 'https_proxy' => $proxy, 'HTTPS_PROXY' => $proxy, 'ALL_PROXY' => $proxy, 'all_proxy' => $proxy, 'NO_PROXY' => '', 'no_proxy' => ''] as $k => $v) {
                $env[$k] = getenv($k);
                putenv($k . '=' . $v);
            }
        }
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', 'Ajax_Snippets_ReadOnly_File_Stream');
        Ajax_Snippets_ReadOnly_File_Stream::$refused = [];
        $GLOBALS['ajax_snippets_readonly_io'] = ['wrappers' => $removed, 'env' => $env];
    }

    function ajax_snippets_readonly_io_unlock()
    {
        if (!isset($GLOBALS['ajax_snippets_readonly_io'])) {
            return;
        }
        $saved = $GLOBALS['ajax_snippets_readonly_io'];
        unset($GLOBALS['ajax_snippets_readonly_io']);
        stream_wrapper_restore('file');
        foreach ($saved['wrappers'] as $w) {
            @stream_wrapper_restore($w);
        }
        foreach ($saved['env'] as $k => $v) {
            putenv($v === false ? $k : $k . '=' . $v);
        }
    }

    /**
     * Refuse snippet source that reaches what the runtime locks cannot.
     *
     * @throws \RuntimeException naming the first refused construct and its line
     */
    function ajax_snippets_readonly_check_code($code)
    {
        $deny_fn = '~^(exec|shell_exec|system|passthru|popen|proc_\w+|pcntl_\w+|posix_\w+'
            . '|mail|mb_send_mail|imap_\w+|error_log|syslog'
            . '|curl_\w+|fsockopen|pfsockopen|stream_socket_\w+|socket_\w+|ftp_\w+|ssh2_\w+'
            . '|mysqli_\w+|mysql_\w+|pg_\w+|sqlite_\w+|oci\w+|odbc_\w+|sqlsrv_\w+|dba_\w+'
            . '|apcu_\w+|opcache_\w+|shmop_\w+|sem_\w+|shm_\w+|msg_\w+|session_\w+'
            . '|tempnam|tmpfile|symlink|link|lchown|lchgrp|move_uploaded_file'
            . '|stream_wrapper_\w+|ini_set|ini_alter|ini_restore|set_include_path|putenv|dl|apache_setenv'
            . '|register_shutdown_function|register_tick_function'
            . '|call_user_func|call_user_func_array|forward_static_call|forward_static_call_array|create_function|assert'
            . '|remove_filter|remove_action|remove_all_filters|remove_all_actions|class_alias)$~i';
        $deny_class = '~^(wpdb|PDO|mysqli|SQLite3|ZipArchive|Phar|PharData|SoapClient|Redis|RedisCluster|Memcache|Memcached'
            . '|Imagick|Gmagick|Closure|Reflection\w*)$~i';
        $hint = ' Read-only snippets may only read: use WordPress and WooCommerce functions with names written out,'
            . ' $wpdb->get_results/get_var/get_col/get_row and file reads.';

        $names = [T_STRING];
        if (defined('T_NAME_FULLY_QUALIFIED')) {
            $names[] = T_NAME_FULLY_QUALIFIED;
        }
        $member_ops = [T_OBJECT_OPERATOR, T_DOUBLE_COLON];
        if (defined('T_NULLSAFE_OBJECT_OPERATOR')) {
            $member_ops[] = T_NULLSAFE_OBJECT_OPERATOR;
        }

        $toks = [];
        foreach (token_get_all((string) $code) as $t) {
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML], true)) {
                continue;
            }
            $toks[] = $t;
        }
        $line = 1;
        $refuse = function ($what) use (&$line, $hint) {
            throw new \RuntimeException('Read-only: snippet refused before running: ' . $what . ' (line ' . $line . ').' . $hint);
        };
        $text = function ($t) { return is_array($t) ? $t[1] : $t; };
        $kind = function ($t) { return is_array($t) ? $t[0] : $t; };

        $n = count($toks);
        for ($i = 0; $i < $n; $i++) {
            $t = $toks[$i];
            $k = $kind($t);
            $line = is_array($t) ? $t[2] : $line;
            $prev = $i > 0 ? $kind($toks[$i - 1]) : null;
            $next = $i + 1 < $n ? $kind($toks[$i + 1]) : null;

            if ($k === T_EVAL || $k === '`') {
                $refuse($k === '`' ? 'backticks' : 'eval');
            }
            if (in_array($k, $names, true)) {
                $name = ltrim($text($t), '\\');
                $is_member = in_array($prev, $member_ops, true);
                if ($next === '(' && !$is_member && $prev !== T_FUNCTION && $prev !== T_NEW && preg_match($deny_fn, $name)) {
                    $refuse('call to ' . $name . '()');
                }
                if ($next === T_AS && (preg_match($deny_fn, $name) || preg_match($deny_class, $name))) {
                    $refuse('alias of ' . $name);
                }
                if (($prev === T_NEW || $prev === T_EXTENDS || $next === T_DOUBLE_COLON) && !$is_member && preg_match($deny_class, $name)) {
                    $refuse('class ' . $name);
                }
                if ($is_member && strtolower($name) === 'dbh') {
                    $refuse('the raw database handle ->dbh');
                }
            }
            if ($k === T_NEW && in_array($next, [T_VARIABLE, '('], true)) {
                $refuse('new with a class name computed at runtime');
            }
            if ($k === T_VARIABLE && ($next === '(' || $next === T_DOUBLE_COLON)) {
                $refuse('call through a variable (' . $text($t) . ')');
            }
            if (in_array($k, [')', ']', '}'], true) && $next === '(') {
                $refuse('call of a computed callable');
            }
            if (in_array($k, $member_ops, true) && in_array($next, [T_VARIABLE, '{', '$'], true)) {
                $refuse('member name computed at runtime');
            }
            if ($k === T_VARIABLE && strtolower($text($t)) === '$wp_filter') {
                $refuse('$wp_filter');
            }
            if ($k === T_CONSTANT_ENCAPSED_STRING || $k === T_ENCAPSED_AND_WHITESPACE) {
                $s = $text($t);
                if ($k === T_CONSTANT_ENCAPSED_STRING) {
                    $s = substr($s, 1, -1);
                }
                $s = ltrim(trim($s), '\\');
                // 'link' and 'dl' are everyday words (meta keys); class names as strings are only dangerous
                // through new $x / call_user_func / Reflection, which are refused above.
                if (preg_match($deny_fn, $s) && !in_array(strtolower($s), ['link', 'dl'], true)) {
                    $refuse('the name ' . $s . ' as a string (callbacks by name)');
                }
                if (preg_match('~dbh\b|wp_filter~i', $s)) {
                    $refuse('a string naming dbh or wp_filter');
                }
            }
        }
    }
}
