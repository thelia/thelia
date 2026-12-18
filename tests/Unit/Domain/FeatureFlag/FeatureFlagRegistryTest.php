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

namespace Thelia\Tests\Unit\Domain\FeatureFlag;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Thelia\Core\TheliaKernel;
use Thelia\Domain\FeatureFlag\CoreFeatureFlags;
use Thelia\Domain\FeatureFlag\Exception\UnknownFeatureFlagException;
use Thelia\Domain\FeatureFlag\FeatureFlag;
use Thelia\Domain\FeatureFlag\FeatureFlagProviderInterface;
use Thelia\Domain\FeatureFlag\FeatureFlagRegistry;

final class FeatureFlagRegistryTest extends TestCase
{
    public function testAFlagIsFoundByItsKeyAndTheFlagsComeInKeyOrder(): void
    {
        $registry = new FeatureFlagRegistry([
            self::provider(self::flag('zeta')),
            self::provider(self::flag('alpha'), self::flag('mu')),
        ]);

        self::assertSame('mu', $registry->get('mu')->key);
        self::assertTrue($registry->has('alpha'));
        self::assertFalse($registry->has('omega'));
        self::assertSame(['alpha', 'mu', 'zeta'], array_keys($registry->all()));
    }

    public function testAnUndeclaredFlagIsRefused(): void
    {
        $this->expectException(UnknownFeatureFlagException::class);

        (new FeatureFlagRegistry([self::provider(self::flag('alpha'))]))->get('alpah');
    }

    public function testAFlagDeclaredTwiceIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('"alpha" is declared twice');

        (new FeatureFlagRegistry([self::provider(self::flag('alpha')), self::provider(self::flag('alpha'))]))->all();
    }

    public function testTheStoreSettingAndTheVariableAreNamedAfterTheKey(): void
    {
        $flag = self::flag('new_checkout');

        self::assertSame('feature_flag.new_checkout', $flag->configName());
        self::assertSame('FEATURE_FLAG_NEW_CHECKOUT', $flag->environmentVariable());
    }

    /**
     * @param array{key: string, description: string, introducedIn: string, removedIn: string} $arguments
     */
    #[DataProvider('invalidDeclarations')]
    public function testAnIncompleteDeclarationIsRefused(array $arguments, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new FeatureFlag(...$arguments);
    }

    /**
     * @return iterable<string, array{array{key: string, description: string, introducedIn: string, removedIn: string}, string}>
     */
    public static function invalidDeclarations(): iterable
    {
        $valid = ['key' => 'new_checkout', 'description' => 'Serve the new checkout.', 'introducedIn' => '3.5', 'removedIn' => '3.7'];

        yield 'a key with an upper case letter' => [['key' => 'NewCheckout'] + $valid, 'lower case letters'];
        yield 'a key with a dash' => [['key' => 'new-checkout'] + $valid, 'lower case letters'];
        yield 'a key starting with a digit' => [['key' => '2checkout'] + $valid, 'lower case letters'];
        yield 'no description' => [['description' => ' '] + $valid, 'needs a description'];
        yield 'no removal version' => [['removedIn' => ''] + $valid, 'version for removedIn'];
        yield 'a removal version that is not one' => [['removedIn' => 'next'] + $valid, 'version for removedIn'];
        yield 'removed in the version it appears in' => [['removedIn' => '3.5'] + $valid, 'after the one it appears in'];
        yield 'removed in the version it appears in, written with a patch number' => [['removedIn' => '3.5.0'] + $valid, 'after the one it appears in'];
        yield 'removed before it appears' => [['removedIn' => '3.4'] + $valid, 'after the one it appears in'];
    }

    public function testAFlagIsOverdueFromTheVersionItAnnouncedItsRemovalIn(): void
    {
        $flag = self::flag('new_checkout');

        self::assertFalse($flag->isOverdueIn('3.6.9'));
        self::assertTrue($flag->isOverdueIn('3.7'));
        self::assertTrue($flag->isOverdueIn('3.7.0'));
        self::assertTrue($flag->isOverdueIn('4.0.0'));
    }

    /**
     * A flag kept past its removal version is a permanent branch in the code: once the core
     * reaches that version, the flag and the code it guarded have to go.
     */
    public function testNoFlagOfTheCoreIsKeptPastItsRemovalVersion(): void
    {
        $overdue = [];

        foreach ((new CoreFeatureFlags())->featureFlags() as $flag) {
            if ($flag->isOverdueIn(TheliaKernel::THELIA_VERSION)) {
                $overdue[] = \sprintf('%s (removal announced in %s)', $flag->key, $flag->removedIn);
            }
        }

        self::assertSame([], $overdue, 'Remove these flags and the code they guard, and announce it in the changelog.');
    }

    private static function flag(string $key): FeatureFlag
    {
        return new FeatureFlag($key, 'A flag.', '3.5', '3.7');
    }

    private static function provider(FeatureFlag ...$flags): FeatureFlagProviderInterface
    {
        return new readonly class(array_values($flags)) implements FeatureFlagProviderInterface {
            /**
             * @param list<FeatureFlag> $flags
             */
            public function __construct(private array $flags)
            {
            }

            public function featureFlags(): iterable
            {
                return $this->flags;
            }
        };
    }
}
