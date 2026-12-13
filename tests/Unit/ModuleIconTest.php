<?php

/** The manager icon pair: a Tabler name the installed set has (3.6) and a Font Awesome 5 fallback (3.5). */
it('names a manager icon the Tabler set has, with a Font Awesome fallback', function () {
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/aFinaStripeServiceProvider.php');
    preg_match("/MODULE_ICON = '([^']+)'/", $source, $icon);
    preg_match("/MODULE_ICON_FALLBACK = '([^']+)'/", $source, $fallback);

    expect($icon[1] ?? '')->toMatch('/^tabler-[a-z0-9-]+$/')
        ->and($fallback[1] ?? '')->toMatch('/^fab? fa-[a-z0-9-]+$/');

    $package = 'secondnetwork/blade-tabler-icons';
    if (class_exists(Composer\InstalledVersions::class) && Composer\InstalledVersions::isInstalled($package)) {
        $svg = Composer\InstalledVersions::getInstallPath($package) . '/resources/svg/' . substr($icon[1], 7) . '.svg';
        expect(is_file($svg))->toBeTrue();
    }
});
