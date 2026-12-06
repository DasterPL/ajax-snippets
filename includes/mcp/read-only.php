<?php

defined('ABSPATH') || exit;

/**
 * Read-only snippet runs (POST /execute-read-only).
 *
 * The snippet runs inside a MySQL transaction that is always rolled back, with
 * the obvious non-database side doors closed for the duration:
 *   - statements that would end the transaction (DDL, COMMIT, LOCK, ...) are
 *     refused before they reach MySQL, so they cannot commit what came before;
 *   - wp_mail() sends nothing (pre_wp_mail);
 *   - outgoing HTTP through the WP API is refused (pre_http_request), reads too;
 *   - $wp_filesystem / WP_Filesystem() can read but not write;
 *   - the object cache is swapped for an empty in-memory one, so writes never
 *     reach a persistent cache (Redis, Memcached) behind a drop-in.
 * Tables that are not InnoDB (MyISAM, MEMORY, ...) ignore ROLLBACK, so any
 * statement other than a plain read that names one is refused; reading them works.
 * shortcut: a trigger on an InnoDB table that writes into such a table is not
 * seen; check triggers if that ever matters.
 *
 * shortcut: PHP's own I/O is not covered — file_put_contents/fopen/unlink/
 * error_log, mail(), PHPMailer used directly, curl/fsockopen, exec, a second
 * DB connection (new wpdb, mysqli_connect, HyperDB/LudicrousDB), and object
 * cache drop-ins whose wp_cache_* functions do not go through
 * $GLOBALS['wp_object_cache']. Good enough for diagnosis by a supervised agent;
 * upgrade (per-site SELECT-only DB user, disable_functions sandbox) before
 * handing read-only access to anything unsupervised.
 */

if (!function_exists('ajax_snippets_readonly_run')) {
    /**
     * Run $fn read-only. Whatever $fn returns is returned; its writes are not kept.
     *
     * @throws \RuntimeException when the database cannot roll back
     * @throws \Throwable from $fn
     */
    function ajax_snippets_readonly_run(callable $fn)
    {
        global $wpdb;

        $others = $wpdb->get_col(
            "SELECT TABLE_NAME FROM information_schema.TABLES"
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND IFNULL(ENGINE, '') <> 'InnoDB'"
        );
        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Read-only refused: cannot check table engines: ' . $wpdb->last_error);
        }
        $GLOBALS['ajax_snippets_readonly_nontx'] = array_map('strval', (array) $others);

        if ($wpdb->query('START TRANSACTION') === false) {
            throw new \RuntimeException('Read-only refused: START TRANSACTION failed: ' . $wpdb->last_error);
        }

        $cache = $GLOBALS['wp_object_cache'] ?? null;
        $fs    = $GLOBALS['wp_filesystem'] ?? null;
        $GLOBALS['wp_object_cache'] = new Ajax_Snippets_ReadOnly_Cache();
        $GLOBALS['wp_filesystem']   = ajax_snippets_readonly_filesystem();

        $hooks = [
            ['query', 'ajax_snippets_readonly_filter_query', 1],
            ['pre_wp_mail', 'ajax_snippets_readonly_refuse_mail', 1],
            ['pre_http_request', 'ajax_snippets_readonly_refuse_http', 1],
            ['filesystem_method', 'ajax_snippets_readonly_fs_method', 1],
            ['filesystem_method_file', 'ajax_snippets_readonly_fs_file', 2],
        ];
        foreach ($hooks as [$hook, $cb, $args]) {
            add_filter($hook, $cb, PHP_INT_MAX, $args);
        }

        try {
            return $fn();
        } finally {
            remove_filter('query', 'ajax_snippets_readonly_filter_query', PHP_INT_MAX);
            $wpdb->query('ROLLBACK');
            foreach ($hooks as [$hook, $cb]) {
                remove_filter($hook, $cb, PHP_INT_MAX);
            }
            $GLOBALS['wp_object_cache'] = $cache;
            $GLOBALS['wp_filesystem']   = $fs;
            unset($GLOBALS['ajax_snippets_readonly_nontx']);
        }
    }

    /**
     * Allow-list of statements that keep the transaction open. Anything else
     * (CREATE/ALTER/DROP/TRUNCATE/RENAME, COMMIT, LOCK TABLES, SET autocommit,
     * CALL, LOAD DATA, INTO OUTFILE, ...) is refused.
     */
    function ajax_snippets_readonly_filter_query($query)
    {
        $q = ltrim(preg_replace('~^(\s|/\*.*?\*/|\()+~s', '', (string) $query));
        $ok = preg_match('~^(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|WITH|INSERT|UPDATE|DELETE|REPLACE)\b~i', $q)
            && !preg_match('~\bINTO\s+(OUT|DUMP)FILE\b~i', $q);
        if (!$ok && preg_match('~^SET\b~i', $q)) {
            $ok = !preg_match('~\b(AUTOCOMMIT|TRANSACTION|GLOBAL|PERSIST|PERSIST_ONLY|PASSWORD)\b|@@global~i', $q);
        }
        if (!$ok) {
            throw new \RuntimeException('Read-only: statement refused: ' . substr($q, 0, 120));
        }
        // Anything but a plain read may write; on a table that ignores ROLLBACK that write would stay.
        if (!preg_match('~^(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|SET)\b~i', $q)) {
            foreach ($GLOBALS['ajax_snippets_readonly_nontx'] ?? [] as $table) {
                if (preg_match('~(?<![A-Za-z0-9_$])' . preg_quote($table, '~') . '(?![A-Za-z0-9_$])~i', $q)) {
                    throw new \RuntimeException(
                        'Read-only: statement refused: ' . $table . ' is not InnoDB and would keep the change: ' . substr($q, 0, 120)
                    );
                }
            }
        }
        return $query;
    }

    function ajax_snippets_readonly_refuse_mail($short)
    {
        return false;
    }

    function ajax_snippets_readonly_refuse_http($pre)
    {
        return new WP_Error('ajax_snippets_read_only', 'Read-only run: outgoing HTTP requests are disabled.');
    }

    function ajax_snippets_readonly_fs_method($method)
    {
        return 'AjaxSnippetsReadOnly';
    }

    function ajax_snippets_readonly_fs_file($file, $method = '')
    {
        return $method === 'AjaxSnippetsReadOnly' ? __DIR__ . '/read-only-filesystem.php' : $file;
    }

    function ajax_snippets_readonly_filesystem()
    {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        require_once __DIR__ . '/read-only-filesystem.php';
        return new WP_Filesystem_AjaxSnippetsReadOnly(null);
    }
}

if (!class_exists('Ajax_Snippets_ReadOnly_Cache')) {
    /**
     * Empty, request-only object cache used during a read-only run. Starts
     * empty so reads come from the database (inside the transaction) and
     * writes die with the run.
     */
    class Ajax_Snippets_ReadOnly_Cache
    {
        private $data = [];

        public function get($key, $group = 'default', $force = false, &$found = null)
        {
            $found = isset($this->data[$group ?: 'default']) && array_key_exists($key, $this->data[$group ?: 'default']);
            return $found ? $this->data[$group ?: 'default'][$key] : false;
        }

        public function get_multiple($keys, $group = 'default', $force = false)
        {
            $out = [];
            foreach ($keys as $k) {
                $out[$k] = $this->get($k, $group);
            }
            return $out;
        }

        public function set($key, $value, $group = 'default', $expire = 0)
        {
            $this->data[$group ?: 'default'][$key] = is_object($value) ? clone $value : $value;
            return true;
        }

        public function add($key, $value, $group = 'default', $expire = 0)
        {
            $this->get($key, $group, false, $found);
            return $found ? false : $this->set($key, $value, $group);
        }

        public function replace($key, $value, $group = 'default', $expire = 0)
        {
            $this->get($key, $group, false, $found);
            return $found ? $this->set($key, $value, $group) : false;
        }

        public function delete($key, $group = 'default', $deprecated = false)
        {
            $this->get($key, $group, false, $found);
            unset($this->data[$group ?: 'default'][$key]);
            return $found;
        }

        public function incr($key, $offset = 1, $group = 'default')
        {
            $this->get($key, $group, false, $found);
            if (!$found) {
                return false;
            }
            $v = max(0, (int) $this->data[$group ?: 'default'][$key] + (int) $offset);
            $this->data[$group ?: 'default'][$key] = $v;
            return $v;
        }

        public function decr($key, $offset = 1, $group = 'default')
        {
            return $this->incr($key, -(int) $offset, $group);
        }

        public function flush()
        {
            $this->data = [];
            return true;
        }

        public function flush_group($group)
        {
            unset($this->data[$group]);
            return true;
        }

        /** *_multiple, flush_runtime, add_global_groups, switch_to_blog, close, ... */
        public function __call($name, $args)
        {
            if (substr($name, -9) === '_multiple' && is_array($args[0] ?? null)) {
                $single = substr($name, 0, -9);
                $out = [];
                foreach ($args[0] as $k => $v) {
                    $out[$single === 'delete' ? $v : $k] = $single === 'delete'
                        ? $this->delete($v, $args[1] ?? 'default')
                        : $this->$single($k, $v, $args[1] ?? 'default');
                }
                return $out;
            }
            return $name === 'flush_runtime' ? $this->flush() : true;
        }
    }
}
