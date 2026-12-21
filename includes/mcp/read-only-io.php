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
 * an allow-list of what may be called at all, because library code reaches
 * what these locks cannot (Imagick writing files, PHPMailer starting a process,
 * a destructor running after the rollback).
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
     * Allow-list of what a read-only snippet may do, checked on its source
     * before it runs. The runtime locks cannot see into library code (Imagick
     * writing a file, PHPMailer's popen, a destructor running after the
     * rollback), so the snippet may only reach code that reads:
     *   - PHP builtins from the list below (strings, arrays, math, dates, JSON,
     *     PCRE, reading files and directories);
     *   - WordPress, WooCommerce and plugin functions named in the closed list
     *     below, each reviewed for what it reaches (a reading name is not enough:
     *     wc_get_template includes any file, wp_get_attachment_image_src can make
     *     Imagick write a resized copy);
     *   - methods that read (get*, is*, has*, ..., $wpdb->prepare/esc_like,
     *     DateTime::format);
     *   - new: query, date, Reflection and directory-iterator classes, WC_Coupon,
     *     WC_Customer, WC_Order, WC_Product;
     *   - global: $wpdb and a few read-only globals, never assigned to;
     *   - require: ABSPATH . 'wp-admin/includes/<file>.php' only.
     * Callbacks must be a closure or a quoted name that passes the same check.
     * Refused: class, function, enum and namespace declarations (so no
     * destructors), assignments to object properties, exit, eval, backticks,
     * goto, declare, $GLOBALS, variable variables and every call through a name
     * computed at runtime.
     * shortcut: a method is trusted on its reading name (->get_*); one that writes
     * files or runs a process behind such a name would get through. Upgrade: list
     * methods per class like functions.
     *
     * @throws \RuntimeException naming the first refused construct and its line
     */
    function ajax_snippets_readonly_check_code($code)
    {
        static $builtin = null;
        if ($builtin === null) {
            $builtin = array_flip(preg_split('~\s+~', trim('
                abs array_chunk array_column array_combine array_count_values array_diff array_diff_assoc
                array_diff_key array_fill array_fill_keys array_filter array_flip array_intersect
                array_intersect_assoc array_intersect_key array_is_list array_key_exists array_key_first
                array_key_last array_keys array_map array_merge array_merge_recursive array_pad array_pop
                array_product array_push array_rand array_reduce array_replace array_reverse array_search
                array_shift array_slice array_splice array_sum array_unique array_unshift array_values
                array_walk arsort asort base64_decode base64_encode basename bin2hex boolval ceil checkdate
                class_exists clearstatcache compact count crc32 ctype_alnum ctype_alpha ctype_digit
                ctype_lower ctype_space ctype_upper current date date_create date_default_timezone_get
                dechex defined dirname disk_free_space disk_total_space end explode extension_loaded fclose
                feof fgets file file_exists file_get_contents fileatime filectime filemtime fileowner
                fileperms filesize filetype floatval floor fopen fread fseek fstat ftell function_exists
                get_class get_class_methods get_included_files get_loaded_extensions get_object_vars
                get_parent_class getenv gettype glob gmdate gmmktime hash hash_algos hash_file hexdec hrtime
                html_entity_decode htmlentities htmlspecialchars http_build_query iconv implode in_array
                ini_get interface_exists intdiv intval is_array is_bool is_callable is_dir is_file is_float
                is_int is_integer is_link is_null is_numeric is_object is_readable is_scalar is_string
                is_writable iterator_count iterator_to_array json_decode json_encode json_last_error
                json_last_error_msg key krsort ksort lcfirst levenshtein ltrim max mb_convert_case
                mb_strlen mb_strpos mb_strtolower mb_strtoupper mb_substr md5 md5_file
                memory_get_peak_usage memory_get_usage method_exists microtime min mktime natcasesort
                natsort next nl2br number_format opcache_get_configuration opcache_get_status parse_url
                pathinfo php_sapi_name php_uname phpversion pow preg_grep preg_last_error preg_match
                preg_match_all preg_quote preg_replace preg_replace_callback preg_split prev
                property_exists random_int range rawurldecode rawurlencode realpath reset round rsort rtrim
                scandir serialize sha1 sha1_file similar_text simplexml_load_file simplexml_load_string
                sort sprintf sqrt stat str_contains str_ends_with str_pad str_repeat str_replace str_split
                str_starts_with str_word_count strcasecmp strcmp strip_tags stripos stripslashes strlen
                strncasecmp strncmp strpos strrchr strrev strrpos strstr strtolower strtotime strtoupper
                strval substr substr_count sys_getloadavg time timezone_identifiers_list trim uasort
                ucfirst ucwords uksort uniqid urldecode urlencode usort version_compare vsprintf wordwrap
            ')));
        }
        // Closed list, built from what the pilot called in its runs up to 21.12.2026. A name is added
        // only after reading what it reaches. Left out on purpose: template loaders (wc_get_template*,
        // get_template_part, load_template, get_header...: include any file), apply_filters/do_action
        // (any callback), maybe_unserialize (object injection), get_plugin_data (loads translation
        // files), wc_get_container (any service), wp_get_image_editor and HTML renderers.
        $userland = array_flip(preg_split('~\s+~', trim('
            get_option get_site_option get_network_option get_transient get_site_transient wp_load_alloptions
            get_post_meta get_term_meta get_user_meta get_comment_meta get_metadata wp_cache_get
            wp_using_ext_object_cache
            get_post get_posts get_post_field get_post_status get_post_type get_post_mime_type get_post_types
            get_post_type_object get_post_stati get_post_thumbnail_id get_page_by_path get_pages get_children
            get_post_ancestors wp_get_post_parent_id get_the_title get_permalink get_page_template_slug
            get_attached_file wp_get_attachment_url wp_get_attachment_metadata wp_get_attachment_image_src
            wp_get_post_revisions wp_count_posts url_to_postid has_block strip_shortcodes wp_trim_words
            get_terms get_term get_term_by get_the_terms wp_get_post_terms get_object_taxonomies get_taxonomies
            get_taxonomy get_term_link wp_count_terms get_categories get_tags
            get_comments get_comment wp_count_comments
            get_users get_userdata get_user_by get_the_author_meta count_users user_can current_user_can
            wp_roles get_role get_current_user_id
            wp_get_theme wp_get_themes get_template get_stylesheet get_template_directory get_stylesheet_directory
            get_theme_root get_theme_mods get_theme_mod wp_get_custom_css get_plugins get_mu_plugins get_dropins
            is_plugin_active is_plugin_active_for_network get_file_data
            get_nav_menu_locations wp_get_nav_menus wp_get_nav_menu_items get_registered_nav_menus
            _get_cron_array wp_next_scheduled wp_get_scheduled_event wp_get_schedules has_filter has_action
            did_action
            get_bloginfo get_locale is_multisite get_current_blog_id get_main_site_id get_sites get_blog_details
            get_blog_option site_url home_url admin_url content_url plugins_url includes_url get_site_url
            get_home_url wp_upload_dir wp_get_upload_dir wp_sitemaps_get_server wp_get_environment_type
            is_wp_error
            wp_date current_time wp_timezone wp_timezone_string date_i18n mysql2date human_time_diff
            number_format_i18n size_format wp_json_encode wp_list_pluck wp_strip_all_tags esc_html esc_attr
            esc_url sanitize_text_field sanitize_key absint wp_parse_url wp_basename trailingslashit
            untrailingslashit wp_unslash wp_check_filetype
            wc wc_get_order wc_get_orders wc_get_order_notes wc_get_order_statuses wc_get_order_status_name
            wc_get_product wc_get_products wc_get_product_terms wc_get_product_id_by_sku wc_get_page_id
            wc_get_attribute_taxonomies wc_attribute_taxonomy_name_by_id wc_price wc_format_decimal
            wc_get_is_paid_statuses
            wcs_get_subscription wcs_get_subscriptions wcs_get_subscriptions_for_order
            pll_get_post_language pll_get_post_translations
            get_field acf_get_field acf_get_options_pages
            get_rocket_option get_rocket_cache_ignored_parameters
        ')));
        // Case-sensitive on purpose: getFoo/get_foo/isFoo pass, issue_refund and GET_X do not.
        $method_ok = '~^((get|is|has|can|needs)(_|[A-Z])\w*|get|count|exists|esc_like|prepare|format|date|xpath|have_posts'
            . '|payment_gateways|createFromFormat|offsetGet|offsetExists|current|key|valid)$~';
        $new_ok = array_flip(array_map('strtolower', [
            'WP_Query', 'WP_User_Query', 'WP_Term_Query', 'WP_Comment_Query', 'WC_Order_Query', 'WC_Product_Query',
            'WC_Coupon', 'WC_Customer', 'WC_Order', 'WC_Product', 'stdClass',
            'DateTime', 'DateTimeImmutable', 'DateTimeZone', 'DateInterval', 'DatePeriod',
            'ReflectionClass', 'ReflectionFunction', 'ReflectionMethod', 'ReflectionObject',
            'RecursiveDirectoryIterator', 'RecursiveIteratorIterator', 'DirectoryIterator', 'FilesystemIterator',
        ]));
        $global_ok = ['$wpdb' => 1, '$wp_roles' => 1, '$wp_version' => 1, '$wp_db_version' => 1, '$wp_query' => 1,
            '$post' => 1, '$table_prefix' => 1];
        $hint = ' Read-only snippets may call PHP builtins for strings, arrays, dates, JSON and file reads, WordPress and'
            . ' plugin functions from a closed list (get_option, get_post_meta, get_posts, wc_get_orders, get_plugins, ...;'
            . ' ask for a missing one to be added), getters (->get_*), $wpdb->get_results/'
            . 'get_var/get_col/get_row/prepare, new WP_Query/DateTime/Reflection*, global $wpdb. No classes, named functions,'
            . ' property assignments or names computed at runtime.';

        $names = [T_STRING];
        foreach (['T_NAME_FULLY_QUALIFIED', 'T_NAME_QUALIFIED', 'T_NAME_RELATIVE'] as $c) {
            if (defined($c)) {
                $names[] = constant($c);
            }
        }
        $member_ops = [T_OBJECT_OPERATOR, T_DOUBLE_COLON];
        if (defined('T_NULLSAFE_OBJECT_OPERATOR')) {
            $member_ops[] = T_NULLSAFE_OBJECT_OPERATOR;
        }
        $fn_kinds = defined('T_FN') ? [T_FUNCTION, T_FN] : [T_FUNCTION];
        $declarations = [T_CLASS, T_TRAIT, T_INTERFACE, T_NAMESPACE];
        if (defined('T_ENUM')) {
            $declarations[] = T_ENUM;
        }
        $assign_ops = ['=', T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL, T_CONCAT_EQUAL, T_MOD_EQUAL,
            T_AND_EQUAL, T_OR_EQUAL, T_XOR_EQUAL, T_SL_EQUAL, T_SR_EQUAL, T_POW_EQUAL, T_COALESCE_EQUAL, T_INC, T_DEC];

        $toks = [];
        foreach (token_get_all((string) $code) as $t) {
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML], true)) {
                continue;
            }
            $toks[] = $t;
        }
        $n = count($toks);
        $line = 1;
        $refuse = function ($what) use (&$line, $hint) {
            throw new \RuntimeException('Read-only: snippet refused before running: ' . $what . ' (line ' . $line . ').' . $hint);
        };
        $text = function ($t) { return is_array($t) ? $t[1] : $t; };
        $kind = function ($t) { return is_array($t) ? $t[0] : $t; };

        // Whether a function name may be called (or passed as a callback).
        $fn_allowed = function ($name) use ($builtin, $userland) {
            $lc = strtolower(ltrim($name, '\\'));
            if (!function_exists($lc)) {
                return false;
            }
            if ((new \ReflectionFunction($lc))->isInternal()) {
                return isset($builtin[$lc]);
            }
            return isset($userland[$lc]);
        };
        // Arguments of the call whose '(' is at $start: [label|null|'...', tokens] each.
        $split_args = function ($start) use (&$toks, $n, $kind) {
            $args  = [];
            $cur   = [];
            $depth = 0;
            for ($j = $start + 1; $j < $n; $j++) {
                $k = $kind($toks[$j]);
                if ($depth === 0 && ($k === ',' || $k === ')')) {
                    if ($cur) {
                        $args[] = $cur;
                    }
                    $cur = [];
                    if ($k === ')') {
                        break;
                    }
                    continue;
                }
                if (in_array($k, ['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                    $depth++;
                } elseif (in_array($k, [')', ']', '}'], true)) {
                    $depth--;
                }
                $cur[] = $toks[$j];
            }
            $out = [];
            foreach ($args as $a) {
                $label = null;
                if (count($a) > 1 && $kind($a[0]) === T_STRING && $a[1] === ':') {
                    $label = $a[0][1];
                    $a     = array_slice($a, 2);
                } elseif ($kind($a[0]) === T_ELLIPSIS) {
                    $label = '...';
                }
                $out[] = [$label, $a];
            }
            return $out;
        };
        // A callback written out: a closure, null, or one quoted name that may itself be called.
        $literal_callable = function ($a) use ($kind, $fn_kinds, $fn_allowed) {
            $k0 = $kind($a[0]);
            if (in_array($k0, $fn_kinds, true) || ($k0 === T_STATIC && isset($a[1]) && in_array($kind($a[1]), $fn_kinds, true))) {
                return true;
            }
            if (count($a) !== 1) {
                return false;
            }
            if ($k0 === T_STRING && strtolower($a[0][1]) === 'null') {
                return true;
            }
            return $k0 === T_CONSTANT_ENCAPSED_STRING && $fn_allowed(substr($a[0][1], 1, -1));
        };
        // Builtins by position: PHP 7 reflection has no types there and names vary (usort's $cmp_function).
        $builtin_callback = ['array_map' => 0, 'array_filter' => 1, 'array_walk' => 1, 'array_reduce' => 1,
            'usort' => 1, 'uasort' => 1, 'uksort' => 1, 'preg_replace_callback' => 1];
        $callback_param = function (\ReflectionParameter $p) use ($builtin_callback) {
            $fn = strtolower($p->getDeclaringFunction()->getName());
            if (isset($builtin_callback[$fn]) && $p->getPosition() === $builtin_callback[$fn]) {
                return true;
            }
            $type = $p->getType();
            // shortcut: userland callback parameters are found by type or name only.
            return ($type && stripos((string) $type, 'callable') !== false)
                || preg_match('~callback|callable~i', $p->getName());
        };

        $globals = [];
        for ($i = 0; $i < $n; $i++) {
            $t    = $toks[$i];
            $k    = $kind($t);
            $line = is_array($t) ? $t[2] : $line;
            $prev = $i > 0 ? $kind($toks[$i - 1]) : null;
            $next = $i + 1 < $n ? $kind($toks[$i + 1]) : null;

            // An import renames: use function \exec as get_option; then get_option() runs exec.
            // Only a closure's use (...) is left.
            if ($k === T_USE && $next !== '(') {
                $refuse('use import (names may not be aliased)');
            }
            if ($k === T_EVAL || $k === '`' || $k === T_EXIT || $k === T_GOTO || $k === T_DECLARE || $k === T_HALT_COMPILER) {
                $refuse(is_string($k) ? 'backticks' : token_name($k));
            }
            if (in_array($k, $declarations, true) && $prev !== T_DOUBLE_COLON) {
                $refuse('declaring a ' . strtolower(substr(token_name($k), 2)));
            }
            if ($k === T_FUNCTION && ($next === T_STRING || ($next === '&' && $i + 2 < $n && $kind($toks[$i + 2]) === T_STRING))) {
                $refuse('declaring a named function (use a closure)');
            }
            if (in_array($k, [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
                // Only ABSPATH . 'wp-admin/includes/<file>.php', the way get_plugins() needs it.
                $a = $i + 1 < $n && $kind($toks[$i + 1]) === '(' ? $i + 2 : $i + 1;
                $ok = $a + 2 < $n && $kind($toks[$a]) === T_STRING && $toks[$a][1] === 'ABSPATH' && $toks[$a + 1] === '.'
                    && $kind($toks[$a + 2]) === T_CONSTANT_ENCAPSED_STRING
                    && preg_match('~^[\'"]wp-admin/includes/[a-z0-9-]+\.php[\'"]$~', $toks[$a + 2][1]);
                if (!$ok) {
                    $refuse('include/require of anything but ABSPATH . \'wp-admin/includes/<file>.php\'');
                }
            }
            if ($k === T_GLOBAL) {
                for ($j = $i + 1; $j < $n && $toks[$j] !== ';'; $j++) {
                    if ($kind($toks[$j]) === T_VARIABLE) {
                        if (!isset($global_ok[$toks[$j][1]])) {
                            $refuse('global ' . $toks[$j][1]);
                        }
                        $globals[$toks[$j][1]] = 1;
                    } elseif ($toks[$j] !== ',') {
                        $refuse('global with a computed name');
                    }
                }
            }
            if ($k === T_VARIABLE && $t[1] === '$GLOBALS') {
                $refuse('$GLOBALS');
            }
            if ($k === '$' || $k === T_DOLLAR_OPEN_CURLY_BRACES) {
                $refuse('variable variable ($$x / ${...})');
            }
            if ($k === T_NEW) {
                if (!in_array($next, $names, true)) {
                    $refuse($next === T_CLASS ? 'declaring an anonymous class' : 'new with a class name computed at runtime');
                }
                $class = strtolower(ltrim($toks[$i + 1][1], '\\'));
                if (!isset($new_ok[$class])) {
                    $refuse('new ' . $toks[$i + 1][1]);
                }
            }
            if ($k === T_VARIABLE && ($next === '(' || $next === T_DOUBLE_COLON)) {
                $refuse('call through a variable (' . $t[1] . ')');
            }
            if (in_array($k, [')', ']', '}'], true) && $next === '(') {
                $refuse('call of a computed callable');
            }
            if (in_array($k, $member_ops, true) && !in_array($next, [T_STRING, T_CLASS, T_VARIABLE], true)) {
                $refuse('member name computed at runtime');
            }
            if (in_array($k, $member_ops, true) && $next === T_VARIABLE && ($k !== T_DOUBLE_COLON || ($i + 2 < $n && $kind($toks[$i + 2]) === '('))) {
                $refuse('member name computed at runtime');
            }

            // Calls by name.
            if (in_array($k, $names, true) && $next === '(' && !in_array($prev, $fn_kinds, true) && $prev !== T_NEW) {
                $name = ltrim($t[1], '\\');
                if (in_array($prev, $member_ops, true)) {
                    if (!preg_match($method_ok, $name)) {
                        $refuse('method ' . $name . '() (only getters: get*, is*, has*, ...)');
                    }
                    continue;
                }
                if (!$fn_allowed($name)) {
                    $refuse('call to ' . $name . '()');
                }
                $params = (new \ReflectionFunction(strtolower($name)))->getParameters();
                foreach ($split_args($i + 1) as $pos => [$label, $arg]) {
                    if ($label === '...') {
                        if (count($arg) > 1 && array_filter($params, $callback_param)) {
                            $refuse('argument unpacking into ' . $name . '(), which takes a callback');
                        }
                        continue;
                    }
                    foreach ($params as $p) {
                        $match = $label !== null
                            ? strcasecmp($p->getName(), $label) === 0
                            : ($p->getPosition() === $pos || ($p->isVariadic() && $pos >= $p->getPosition()));
                        if ($match) {
                            if ($callback_param($p) && !$literal_callable($arg)) {
                                $refuse('callback of ' . $name . '() not written out, or not allowed (use a closure)');
                            }
                            break;
                        }
                    }
                }
            }

            // Writes to object properties and to the globals the snippet pulled in.
            if (in_array($k, $assign_ops, true)) {
                if ($prev === T_VARIABLE && isset($globals[$toks[$i - 1][1]])) {
                    $refuse('assignment to global ' . $toks[$i - 1][1]);
                }
                // shortcut: [$o->a] = ... and by-reference arguments (sort($o->a)) are not seen.
                $steps = ($k === T_INC || $k === T_DEC) ? [-1, 1] : [-1];
                foreach ($steps as $dir) {
                    $depth = 0;
                    for ($j = $i + $dir; $j >= 0 && $j < $n; $j += $dir) {
                        $kj = $kind($toks[$j]);
                        $open = $dir < 0 ? [')', ']', '}'] : ['(', '[', '{'];
                        $close = $dir < 0 ? ['(', '[', '{'] : [')', ']', '}'];
                        if (in_array($kj, $open, true)) {
                            $depth++;
                        } elseif (in_array($kj, $close, true)) {
                            if ($depth === 0) {
                                break;
                            }
                            $depth--;
                        } elseif ($depth === 0 && !in_array($kj, array_merge([T_VARIABLE, T_STRING], $member_ops), true)) {
                            break;
                        } elseif ($depth === 0 && in_array($kj, $member_ops, true)) {
                            $refuse('assignment to an object or class property');
                        }
                    }
                }
            }
        }
    }
}
