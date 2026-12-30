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

namespace Thelia\Domain\Customer\Service;

use Thelia\Domain\Customer\Password\PasswordCriterion;
use Thelia\Model\ConfigQuery;

/**
 * The one rule a password chosen by or for a customer must meet, wherever it is set.
 * It is never applied at sign-in: a password accepted earlier keeps working.
 */
final readonly class CustomerPasswordRule
{
    public const int DEFAULT_MINIMUM_LENGTH = 12;

    /** Classes are Unicode ones: whatever is neither a letter with a case nor a digit is special. */
    private const array PATTERNS = [
        'LowercaseLetter' => '/\p{Ll}/u',
        'UppercaseLetter' => '/\p{Lu}/u',
        'Digit' => '/\p{Nd}/u',
        'SpecialCharacter' => '/[^\p{Ll}\p{Lu}\p{Nd}]/u',
    ];

    public function minimumLength(): int
    {
        return (int) ConfigQuery::read('password.length', self::DEFAULT_MINIMUM_LENGTH);
    }

    /**
     * @return list<PasswordCriterion>
     */
    public function unmetCriteria(#[\SensitiveParameter] string $password): array
    {
        $unmet = [];

        foreach (PasswordCriterion::cases() as $criterion) {
            $isMet = PasswordCriterion::MinimumLength === $criterion
                ? mb_strlen($password) >= $this->minimumLength()
                : 1 === preg_match(self::PATTERNS[$criterion->name], $password);

            if (!$isMet) {
                $unmet[] = $criterion;
            }
        }

        return $unmet;
    }
}
