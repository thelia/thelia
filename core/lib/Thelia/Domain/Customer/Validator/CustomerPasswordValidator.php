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

namespace Thelia\Domain\Customer\Validator;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Customer\Password\PasswordCriterion;
use Thelia\Domain\Customer\Service\CustomerPasswordRule;

/**
 * One violation for each criterion the password does not meet.
 */
final class CustomerPasswordValidator extends ConstraintValidator
{
    // The default matters: the validator of the Thelia forms builds validators without the container.
    public function __construct(
        private readonly CustomerPasswordRule $passwordRule = new CustomerPasswordRule(),
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof CustomerPassword) {
            throw new UnexpectedTypeException($constraint, CustomerPassword::class);
        }

        if (null === $value || '' === $value) {
            return;
        }

        if (!\is_string($value)) {
            throw new UnexpectedValueException($value, 'string');
        }

        foreach ($this->passwordRule->unmetCriteria($value) as $criterion) {
            $this->context->buildViolation($this->message($criterion))->addViolation();
        }
    }

    private function message(PasswordCriterion $criterion): string
    {
        $translator = Translator::getInstance();

        return match ($criterion) {
            PasswordCriterion::MinimumLength => $translator->trans(
                'Your password must be at least %length characters long.',
                ['%length' => $this->passwordRule->minimumLength()],
            ),
            PasswordCriterion::LowercaseLetter => $translator->trans('Your password must contain a lowercase letter.'),
            PasswordCriterion::UppercaseLetter => $translator->trans('Your password must contain an uppercase letter.'),
            PasswordCriterion::Digit => $translator->trans('Your password must contain a digit.'),
            PasswordCriterion::SpecialCharacter => $translator->trans('Your password must contain a special character.'),
        };
    }
}
