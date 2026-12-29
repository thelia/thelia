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

use Thelia\Domain\Customer\Service\CustomerTitleService;
use Thelia\Domain\Localization\Service\LangService;
use Thelia\Model\CustomerTitleI18nQuery;
use Thelia\Model\CustomerTitleQuery;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Test\IntegrationTestCase;

final class CustomerTitleServiceTest extends IntegrationTestCase
{
    public function testATitleWithoutALabelInTheLanguageOfTheBuyerIsNamedInTheDefaultLanguage(): void
    {
        $this->writeLabels('it_IT', null);

        $choices = $this->choicesIn('it_IT');

        self::assertSame($this->titleIds(), array_values($choices));
        $defaultLocale = Lang::getDefaultLanguage()->getLocale();
        foreach ($choices as $label => $id) {
            self::assertSame(CustomerTitleI18nQuery::create()->filterById($id)->filterByLocale($defaultLocale)->findOne()?->getLong(), $label);
        }
    }

    public function testAShopWhoseLanguageNamesNoTitleOffersTheEnglishOnes(): void
    {
        $this->writeLabels('cs_CZ', null);
        $czech = LangQuery::create()->findOneByLocale('cs_CZ');
        self::assertNotNull($czech);
        $czech->toggleDefault();
        Lang::resetDefaultLanguageCache();

        try {
            $choices = $this->choicesIn('cs_CZ');
        } finally {
            Lang::resetDefaultLanguageCache();
        }

        self::assertSame($this->titleIds(), array_values($choices));
        foreach ($choices as $label => $id) {
            self::assertSame(CustomerTitleI18nQuery::create()->filterById($id)->filterByLocale('en_US')->findOne()?->getLong(), $label);
        }
    }

    public function testTwoTitlesSharingALabelAreBothOffered(): void
    {
        $this->writeLabels('it_IT', 'Signore');

        $choices = $this->choicesIn('it_IT');

        self::assertSame($this->titleIds(), array_values($choices));
        self::assertArrayHasKey('Signore', $choices);
    }

    private function writeLabels(string $locale, ?string $label): void
    {
        foreach ($this->titleIds() as $id) {
            $translation = CustomerTitleI18nQuery::create()->filterById($id)->filterByLocale($locale)->findOneOrCreate();
            $translation->setLong($label)->setShort($label)->save();
        }
    }

    /**
     * @return list<int>
     */
    private function titleIds(): array
    {
        return array_map(
            static fn (mixed $id): int => (int) $id,
            CustomerTitleQuery::create()->orderByPosition()->select('Id')->find()->getData(),
        );
    }

    /**
     * @return array<string, int>
     */
    private function choicesIn(string $locale): array
    {
        $lang = LangQuery::create()->findOneByLocale($locale);
        self::assertNotNull($lang);
        $langService = $this->createStub(LangService::class);
        $langService->method('getLang')->willReturn($lang);

        return (new CustomerTitleService($langService))->getTitleAsFormChoices();
    }
}
