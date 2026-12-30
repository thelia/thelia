<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Thelia\Tests\Unit\Install;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * The hooks the templates of the shipped themes call by their name are seeded by the install:
 * the container build drops the listener of a module on any other hook.
 *
 * A name built from a variable is not read here, such as the `<table id>.table-row` a
 * back-office table falls back on.
 */
final class ThemeHookSeedTest extends TestCase
{
    private const string NAME = "'([a-z0-9_-]+(?:\\.[a-z0-9_-]+)+)'";

    /**
     * @return iterable<string, array{string, int, string, string}>
     */
    public static function themes(): iterable
    {
        yield 'back office' => ['backOffice/default-twig', 2, '(?:safe_hook|hook_block|has_hook|hook_cards)', 'safe_hook'];
        yield 'back office, PDF hooks' => ['backOffice/default-twig', 3, '(?:pdf_hook|pdf_hook_block|has_pdf_hook)', ''];
        yield 'PDF' => ['pdf/default', 3, '(?:hook|hook_block)', 'hook'];
        yield 'e-mail' => ['email/default', 4, '(?:hook|hook_block)', 'hook'];
    }

    #[DataProvider('themes')]
    public function testTheHooksATemplateCallsAreSeeded(string $theme, int $type, string $functions, string $usedFunction): void
    {
        $directory = \dirname(__DIR__, 3).'/templates/'.$theme;

        if (!is_dir($directory)) {
            self::markTestSkipped(\sprintf('The theme %s is not installed.', $theme));
        }

        $called = [];

        foreach (Finder::create()->files()->in($directory)->exclude(['node_modules', 'vendor', 'tests'])->name('*.twig') as $template) {
            $source = (string) preg_replace('/\{#.*?#\}/s', '', $template->getContents());
            preg_match_all('/\b'.$functions.'\(\s*(\[[^\]]*\]|'.self::NAME.')/', $source, $calls);
            $names = $calls[1];

            if (2 === $type) {
                // The hooks a component of the theme renders on behalf of the page.
                preg_match_all('/\b(?:hook|extraColumnsHook|extraColumnsHeaderHook)\s*:\s*('.self::NAME.')\s*[,}\n]/', $source, $properties);
                $names = [...$names, ...$properties[1]];
            }

            foreach ($names as $argument) {
                preg_match_all('/'.self::NAME.'/', $argument, $found);

                foreach ($found[1] as $name) {
                    $called[$name] = $template->getRelativePathname();
                }
            }
        }

        if ('' !== $usedFunction) {
            self::assertNotSame([], $called, \sprintf('No call to %s() was found: this test has lost its subject.', $usedFunction));
        }

        self::assertSame([], array_diff_key($called, $this->hooksSeeded($type)), 'setup/insert.sql.tpl and the update script do not declare these hooks.');
    }

    /**
     * @return array<string, true>
     */
    private function hooksSeeded(int $type): array
    {
        $seed = (string) file_get_contents(\dirname(__DIR__, 3).'/setup/insert.sql');
        preg_match_all("/^\(\d+, '([a-z0-9_.-]+)', ".$type.', \d, \d, \d, \d, \d,/m', $seed, $rows);

        return array_fill_keys($rows[1], true);
    }
}
