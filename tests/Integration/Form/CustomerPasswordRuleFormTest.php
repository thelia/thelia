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

namespace Thelia\Tests\Integration\Form;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormErrorIterator;
use Thelia\Core\Form\TheliaFormFactory;
use Thelia\Form\CustomerCreateForm;
use Thelia\Form\CustomerResetPasswordForm;
use Thelia\Test\IntegrationTestCase;

final class CustomerPasswordRuleFormTest extends IntegrationTestCase
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function formsChoosingAPassword(): iterable
    {
        yield 'customer creation' => [CustomerCreateForm::class];
        yield 'password reset' => [CustomerResetPasswordForm::class];
    }

    /**
     * @param class-string $formClass
     */
    #[DataProvider('formsChoosingAPassword')]
    public function testAFourCharacterPasswordIsRefused(string $formClass): void
    {
        self::assertCount(4, $this->passwordErrors($formClass, 'abcd'));
    }

    /**
     * @param class-string $formClass
     */
    #[DataProvider('formsChoosingAPassword')]
    public function testAPasswordMeetingEveryCriterionIsAccepted(string $formClass): void
    {
        self::assertCount(0, $this->passwordErrors($formClass, 'Sécurisé-2026'));
    }

    private function passwordErrors(string $formClass, string $password): FormErrorIterator
    {
        $form = $this->getService(TheliaFormFactory::class)
            ->createForm($formClass, FormType::class, [], ['csrf_protection' => false])
            ->getForm();

        $form->submit(['password' => $password, 'password_confirm' => $password]);

        return $form->get('password')->getErrors();
    }
}
