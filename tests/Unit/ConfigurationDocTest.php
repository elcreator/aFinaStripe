<?php

/** Flattens nested config arrays into dot keys. */
function cfgDocFlatten(array $values, string $prefix = ''): array
{
    $keys = [];
    foreach ($values as $key => $value) {
        $name = $prefix . $key;
        $keys = array_merge($keys, is_array($value) && $value !== [] ? cfgDocFlatten($value, $name . '.') : [$name]);
    }

    return $keys;
}

function cfgDocText(): string
{
    $file = dirname(__DIR__, 2) . '/docs/configuration.md';

    return is_file($file) ? (string) file_get_contents($file) : '';
}

it('documents every key of config/aFinaStripe.php in docs/configuration.md', function () {
    $keys = cfgDocFlatten(require dirname(__DIR__, 2) . '/config/aFinaStripe.php');
    $doc = cfgDocText();

    expect($keys)->not->toBe([]);
    foreach ($keys as $key) {
        expect($doc)->toContain('`' . $key . '`');
    }
});

it('documents every environment variable read in src', function () {
    $names = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src')) as $file) {
        if ($file->getExtension() === 'php') {
            preg_match_all('/(?:getenv|env)\(\s*[\'"]([A-Z0-9_]+)[\'"]/', (string) file_get_contents($file->getPathname()), $m);
            $names = array_merge($names, $m[1]);
        }
    }
    $doc = cfgDocText();

    expect($names)->not->toBe([]);
    foreach (array_unique($names) as $name) {
        expect($doc)->toContain('`' . $name . '`');
    }
});

it('documents every connection field', function () {
    $doc = cfgDocText();
    $fields = array_column(\Elcreator\aFinaStripe\StripeProvider::manifestDefinition()->configSchema, 'key');

    expect($fields)->not->toBe([]);
    foreach ($fields as $field) {
        expect($doc)->toContain('`' . $field . '`');
    }
});
