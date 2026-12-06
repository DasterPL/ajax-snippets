<?php

defined('ABSPATH') || exit;

/**
 * WP_Filesystem used during a read-only run: reads like the direct method,
 * every write reports failure. Kept in its own file because WP_Filesystem()
 * loads the class by path (filesystem_method_file) and the parent class only
 * exists once wp-admin/includes/class-wp-filesystem-direct.php is loaded.
 */
if (!class_exists('WP_Filesystem_AjaxSnippetsReadOnly') && class_exists('WP_Filesystem_Direct')) {
    class WP_Filesystem_AjaxSnippetsReadOnly extends WP_Filesystem_Direct
    {
        public function put_contents($file, $contents, $mode = false) { return false; }
        public function chgrp($file, $group, $recursive = false) { return false; }
        public function chmod($file, $mode = false, $recursive = false) { return false; }
        public function chown($file, $owner, $recursive = false) { return false; }
        public function copy($source, $destination, $overwrite = false, $mode = false) { return false; }
        public function move($source, $destination, $overwrite = false) { return false; }
        public function delete($file, $recursive = false, $type = false) { return false; }
        public function touch($file, $time = 0, $atime = 0) { return false; }
        public function mkdir($path, $chmod = false, $chown = false, $chgrp = false) { return false; }
        public function rmdir($path, $recursive = false) { return false; }
    }
}
