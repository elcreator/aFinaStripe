<?php

/** Test bootstrap: stubs what the CMS would define at boot instead of booting it. */

require __DIR__ . '/autoload.php';

define('EVO_BASE_PATH', sys_get_temp_dir() . '/');
define('IN_MANAGER_MODE', false);
define('IN_INSTALL_MODE', false);
define('EVO_API_MODE', false);

/** Stands in for `EvolutionCMS\Core` so `evo()` resolves (`EVO_CLASS` is the documented seam). aFina reads `site_timezone` from it. */
final class StripeTestCore
{
    private static ?StripeTestCore $instance = null;

    /** Settings `evo()->getConfig()` answers with. */
    public static array $config = [];

    public function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function getConfig(string $key, $default = null)
    {
        return self::$config[$key] ?? $default;
    }
}

define('EVO_CLASS', StripeTestCore::class);

if (!function_exists('__')) {
    function __($key = null, $replace = [], $locale = null)
    {
        return (string) $key;
    }
}

require __DIR__ . '/helpers.php';
