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

namespace Thelia\Tests\Integration\Domain\Customer;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Validator\Validation;
use Thelia\Domain\Customer\Password\PasswordCriterion;
use Thelia\Domain\Customer\Service\CustomerPasswordRule;
use Thelia\Domain\Customer\Validator\CustomerPassword;
use Thelia\Model\ConfigQuery;
use Thelia\Test\IntegrationTestCase;

final class CustomerPasswordRuleTest extends IntegrationTestCase
{
    /**
     * @return iterable<string, array{string, list<PasswordCriterion>}>
     */
    public static function passwords(): iterable
    {
        yield 'four characters' => ['abcd', [PasswordCriterion::MinimumLength, PasswordCriterion::UppercaseLetter, PasswordCriterion::Digit, PasswordCriterion::SpecialCharacter]];
        yield 'accented letters' => ['Sécurisé-2026', []];
        yield 'no lowercase letter' => ['SECURISE-2026', [PasswordCriterion::LowercaseLetter]];
        yield 'non latin letters and digits' => ['Пароль-пароль-٤', []];
        yield 'eleven characters on more bytes' => ['Ééé-2026-éa', [PasswordCriterion::MinimumLength]];
        yield 'a space is a special character' => ['Securise 2026', []];
    }

    /**
     * @param list<PasswordCriterion> $unmet
     */
    #[DataProvider('passwords')]
    public function testTheCriteriaAPasswordDoesNotMeet(string $password, array $unmet): void
    {
        self::assertSame($unmet, (new CustomerPasswordRule())->unmetCriteria($password));
    }

    public function testTheMinimumLengthIsTheOneOfTheShop(): void
    {
        ConfigQuery::write('password.length', '20');

        self::assertSame([PasswordCriterion::MinimumLength], (new CustomerPasswordRule())->unmetCriteria('Sécurisé-2026'));
    }

    public function testTheConstraintRefusesWithOneViolationPerUnmetCriterionAndLeavesAnEmptyValueToNotBlank(): void
    {
        $validator = Validation::createValidator();

        self::assertCount(4, $validator->validate('abcd', new CustomerPassword()));
        self::assertCount(0, $validator->validate('', new CustomerPassword()));
        self::assertCount(0, $validator->validate(null, new CustomerPassword()));
    }
}
