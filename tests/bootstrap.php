<?php

/** Test bootstrap: stubs what the CMS would define at boot instead of booting it. */

require __DIR__ . '/autoload.php';

define('EVO_BASE_PATH', sys_get_temp_dir() . '/');
define('IN_MANAGER_MODE', false);
define('IN_INSTALL_MODE', false);
define('EVO_API_MODE', false);

if (!function_exists('__')) {
    function __($key = null, $replace = [], $locale = null)
    {
        return (string) $key;
    }
}

require __DIR__ . '/helpers.php';
