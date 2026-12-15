<?php

declare(strict_types=1);

/*
 * Writes a copy of a PHPUnit configuration that records the test impact map, and
 * prints its path. The original file, and the repository it belongs to, stay as
 * they are: the copy sits next to it (its relative paths keep their meaning) and
 * only adds
 *   - this directory's bootstrap.php in front of the original bootstrap,
 *   - the extension of Extension.php,
 *   - the settings the recording reads (where to write, which configuration).
 *
 * Usage, from the project root:
 *   php .github/scripts/test-impact/with-extension.php <config> <part.json> [<suite>]
 *
 * <suite> names the suite of every test of the configuration (the theme has one);
 * without it, the suite comes from the directory of the test.
 *
 * The recording only starts when the run sets THELIA_TEST_IMPACT=1 and loads pcov:
 *   THELIA_TEST_IMPACT=1 php -d pcov.enabled=1 -d pcov.directory=. vendor/bin/phpunit -c <printed path>
 */

$root = realpath(dirname(__DIR__, 3));
[, $config, $output] = $argv + [null, null, null];
$suite = $argv[3] ?? '';
if (null === $config || null === $output) {
    fwrite(STDERR, "Usage: php with-extension.php <config> <part.json> [<suite>]\n");
    exit(2);
}

$configPath = realpath($config);
if (false === $configPath) {
    fwrite(STDERR, "No such configuration: $config\n");
    exit(2);
}
$directory = dirname($configPath);

$document = new DOMDocument();
$document->preserveWhiteSpace = false;
$document->formatOutput = true;
if (!$document->load($configPath)) {
    fwrite(STDERR, "Cannot read $config\n");
    exit(2);
}
$phpunit = $document->documentElement;
if (null === $phpunit || 'phpunit' !== $phpunit->nodeName) {
    fwrite(STDERR, "$config is not a PHPUnit configuration\n");
    exit(2);
}

$originalBootstrap = '';
if ($phpunit->hasAttribute('bootstrap')) {
    $originalBootstrap = $directory.'/'.$phpunit->getAttribute('bootstrap');
    if (!is_file($originalBootstrap)) {
        fwrite(STDERR, "The bootstrap of $config does not exist: $originalBootstrap\n");
        exit(2);
    }
}
$phpunit->setAttribute('bootstrap', __DIR__.'/bootstrap.php');

$child = static function (DOMElement $parent, string $name) use ($document): DOMElement {
    $found = $parent->getElementsByTagName($name)->item(0);
    if ($found instanceof DOMElement && $found->parentNode === $parent) {
        return $found;
    }

    return $parent->appendChild($document->createElement($name));
};

$php = $child($phpunit, 'php');
foreach ([
    'THELIA_TEST_IMPACT_BOOTSTRAP' => $originalBootstrap,
    'THELIA_TEST_IMPACT_ROOT' => $root,
    'THELIA_TEST_IMPACT_CONFIG' => ltrim(substr($configPath, strlen($root)), '/'),
    'THELIA_TEST_IMPACT_SUITE' => $suite,
    'THELIA_TEST_IMPACT_OUTPUT' => str_starts_with($output, '/') ? $output : getcwd().'/'.$output,
] as $name => $value) {
    $server = $php->appendChild($document->createElement('server'));
    $server->setAttribute('name', $name);
    $server->setAttribute('value', $value);
}

$extension = $child($phpunit, 'extensions')->appendChild($document->createElement('bootstrap'));
$extension->setAttribute('class', 'Thelia\TestImpact\Extension');

$copy = $directory.'/phpunit.impact.xml';
$document->save($copy);
echo $copy, "\n";
