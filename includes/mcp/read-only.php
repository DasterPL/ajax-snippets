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
 * PHP's own I/O (files, network stream wrappers, curl) and a pre-run check of
 * the snippet's source: read-only-io.php. With $until_request_end (the REST
 * route) the locks stay on after the rollback until the request ends.
 *
 * shortcut: still not covered — object cache drop-ins whose wp_cache_*
 * functions do not go through $GLOBALS['wp_object_cache'], a plugin's own
 * Redis/Memcached client, and whatever read-only-io.php lists. Good enough for
 * diagnosis by an agent we watch; upgrade (per-site SELECT-only DB user,
 * disable_functions sandbox) before handing read-only access to anything unsupervised.
 */

if (!function_exists('ajax_snippets_readonly_run')) {
    /**
     * Run $fn read-only. Whatever $fn returns is returned; its writes are not kept.
     *
     * @throws \RuntimeException when the database cannot roll back
     * @throws \Throwable from $fn
     */
    function ajax_snippets_readonly_run(callable $fn, $until_request_end = false)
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
        // A write on any other connection (reconnect after close(), timeout, new wpdb) would not be rolled back.
        $GLOBALS['ajax_snippets_readonly_dbh'] = ajax_snippets_readonly_dbh_id();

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
            // No image editor: Imagick and GD write resized copies outside the file:// wrapper.
            ['wp_image_editors', '__return_empty_array', 1],
            // wp_die() would end the request past the finally blocks and the audit record.
            ['wp_die_handler', 'ajax_snippets_readonly_die_handler', 1],
            ['wp_die_ajax_handler', 'ajax_snippets_readonly_die_handler', 1],
            ['wp_die_json_handler', 'ajax_snippets_readonly_die_handler', 1],
            ['wp_die_jsonp_handler', 'ajax_snippets_readonly_die_handler', 1],
            ['wp_die_xmlrpc_handler', 'ajax_snippets_readonly_die_handler', 1],
            ['wp_die_xml_handler', 'ajax_snippets_readonly_die_handler', 1],
        ];
        foreach ($hooks as [$hook, $cb, $args]) {
            add_filter($hook, $cb, PHP_INT_MAX, $args);
        }
        ajax_snippets_readonly_io_lock();

        try {
            return $fn();
        } finally {
            remove_filter('query', 'ajax_snippets_readonly_filter_query', PHP_INT_MAX);
            $wpdb->query('ROLLBACK');
            $GLOBALS['wp_object_cache'] = $cache;
            unset($GLOBALS['ajax_snippets_readonly_nontx'], $GLOBALS['ajax_snippets_readonly_dbh']);
            if ($until_request_end) {
                // What the run queued for later (deferred emails, shutdown hooks, a
                // product sync) runs after the rollback, so the doors stay shut and
                // the database takes only the plugin's own audit row and its cron event.
                add_filter('query', 'ajax_snippets_readonly_after_query', PHP_INT_MAX, 1);
            } else {
                foreach ($hooks as [$hook, $cb]) {
                    remove_filter($hook, $cb, PHP_INT_MAX);
                }
                $GLOBALS['wp_filesystem'] = $fs;
                ajax_snippets_readonly_io_unlock();
            }
        }
    }

    /** During a run, wp_die() throws instead of ending the request; afterwards WordPress's own handler. */
    function ajax_snippets_readonly_die_handler($handler)
    {
        if (!array_key_exists('ajax_snippets_readonly_dbh', $GLOBALS)) {
            return $handler;
        }
        return function ($message) {
            if (is_wp_error($message)) {
                $message = $message->get_error_message();
            }
            throw new \RuntimeException('Read-only: wp_die() during the run: ' . wp_strip_all_tags((string) $message));
        };
    }

    /**
     * For a request that ended inside a run (exit in library code): roll back
     * before anything else writes, keep the locks. Safe to call when no run is open.
     */
    function ajax_snippets_readonly_abort()
    {
        if (!array_key_exists('ajax_snippets_readonly_dbh', $GLOBALS)) {
            return;
        }
        global $wpdb;
        remove_filter('query', 'ajax_snippets_readonly_filter_query', PHP_INT_MAX);
        $wpdb->query('ROLLBACK');
        unset($GLOBALS['ajax_snippets_readonly_nontx'], $GLOBALS['ajax_snippets_readonly_dbh']);
        add_filter('query', 'ajax_snippets_readonly_after_query', PHP_INT_MAX, 1);
    }

    /** The connection the next query will use (wpdb::__get exposes the protected dbh). */
    function ajax_snippets_readonly_dbh_id()
    {
        global $wpdb;
        $dbh = $wpdb->dbh;
        return is_object($dbh) ? spl_object_hash($dbh) : null;
    }

    /**
     * After a run that keeps the locks until the request ends: reads pass, the
     * plugin's audit insert and the cron option write pass, every other write is
     * dropped silently (wpdb::query returns false for an empty query). Silently,
     * because an exception in a shutdown hook would print into the JSON response.
     */
    function ajax_snippets_readonly_after_query($query)
    {
        $q = ajax_snippets_readonly_sql_shape($query);
        if ($q === null) {
            return '';
        }
        $both = $q . "\n" . $query; // see ajax_snippets_readonly_filter_query
        if (preg_match('~^(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\b~i', $q) && !preg_match('~\b(OUT|DUMP)FILE\b~i', $both)) {
            return $query;
        }
        if (ajax_snippets_readonly_set_ok($q, $both)) {
            return $query;
        }
        global $wpdb;
        $audit = function_exists('ajax_snippets_mcp_audit_table') ? ajax_snippets_mcp_audit_table() : null;
        if ($audit && preg_match('~^INSERT\s+INTO\s+`?' . preg_quote($audit, '~') . '`?\s~i', $q)) {
            return $query;
        }
        // wp_schedule_single_event() for the audit push: update_option('cron') as $wpdb->update builds it.
        if (preg_match('~^UPDATE\s+`?' . preg_quote($wpdb->options, '~') . '`?\s+SET\s.*\sWHERE\s+`option_name`\s*=\s*\'cron\'\s*$~is', $q)) {
            return $query;
        }
        return '';
    }

    /**
     * Allow-list of statements that keep the transaction open. Anything else
     * (CREATE/ALTER/DROP/TRUNCATE/RENAME, COMMIT, LOCK TABLES, SET autocommit,
     * CALL, LOAD DATA, INTO OUTFILE, ...) is refused.
     */
    /**
     * The statement as the checks should see it: comments become spaces and
     * leading spaces and brackets go. Null when it holds an executable comment
     * (MySQL /*! ... * /, MariaDB /*M! ... * /): the server runs those as code.
     */
    function ajax_snippets_readonly_sql_shape($query)
    {
        $query = (string) $query;
        if (preg_match('~/\*M?!~', $query)) {
            return null;
        }
        $q = preg_replace('~/\*.*?\*/|(#|--\s)[^\n]*~s', ' ', $query);
        return ltrim($q, " \t\r\n(");
    }

    /**
     * SET forms WordPress and plugins send per connection. Allow-listed, because
     * MariaDB's SET STATEMENT ... FOR <statement> runs any statement, COMMIT too.
     */
    function ajax_snippets_readonly_set_ok($q, $both)
    {
        return preg_match('~^SET\s+(NAMES|CHARACTER\s+SET|CHARSET|@[A-Za-z_]|(SESSION\s+|LOCAL\s+|@@SESSION\.|@@LOCAL\.|@@)?'
                . '(sql_mode|time_zone|group_concat_max_len|sql_big_selects|max_execution_time|max_statement_time'
                . '|wait_timeout|innodb_lock_wait_timeout|lc_time_names|sql_safe_updates)\b)~i', $q)
            && !preg_match('~\b(AUTOCOMMIT|TRANSACTION|GLOBAL|PERSIST|PERSIST_ONLY|PASSWORD|STATEMENT|ROLE|COMPLETION_TYPE)\b|@@global~i', $both);
    }

    function ajax_snippets_readonly_filter_query($query)
    {
        $q = ajax_snippets_readonly_sql_shape($query);
        if ($q === null) {
            throw new \RuntimeException('Read-only: statement refused: executable comment /*! ... */');
        }
        // Forbidden words are looked for in both forms: comment stripping does not know about
        // string literals, so SELECT '#' INTO OUTFILE ... hides the tail in the stripped form,
        // and SELECT '/*', 1 INTO/**/OUTFILE splits INTO from OUTFILE in the raw one. The bare
        // word is refused anywhere, even inside a string: no read needs it.
        $both = $q . "\n" . $query;
        $ok = preg_match('~^(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|WITH|INSERT|UPDATE|DELETE|REPLACE)\b~i', $q)
            && !preg_match('~\b(OUT|DUMP)FILE\b~i', $both);
        if (!$ok) {
            $ok = ajax_snippets_readonly_set_ok($q, $both);
        }
        if (!$ok) {
            throw new \RuntimeException('Read-only: statement refused: ' . substr($q, 0, 120));
        }
        // Anything but a plain read may write; on a table that ignores ROLLBACK that write would stay.
        if (!preg_match('~^(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|SET)\b~i', $q)) {
            // ... and so would one on a connection other than the transaction's.
            // shortcut: HyperDB/LudicrousDB switch connections per query, so writes there may be refused; reads still work.
            if (ajax_snippets_readonly_dbh_id() !== ($GLOBALS['ajax_snippets_readonly_dbh'] ?? false)) {
                throw new \RuntimeException('Read-only: statement refused: the database connection changed during the run: ' . substr($q, 0, 120));
            }
            foreach ($GLOBALS['ajax_snippets_readonly_nontx'] ?? [] as $table) {
                // The raw text: stripping comments could hide a table name.
                if (preg_match('~(?<![A-Za-z0-9_$])' . preg_quote($table, '~') . '(?![A-Za-z0-9_$])~i', (string) $query)) {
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
