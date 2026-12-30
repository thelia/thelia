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

use Thelia\Domain\Localization\Service\LangService;
use Thelia\Model\CustomerTitle;
use Thelia\Model\CustomerTitleQuery;
use Thelia\Model\Lang;

class CustomerTitleService
{
    public function __construct(
        private LangService $langService,
    ) {
    }

    public function getTitleAsFormChoices(): array
    {
        $lang = $this->langService->getLang();
        $choices = [];
        $customerTitles = CustomerTitleQuery::create()
            ->orderByPosition()
            ->joinWithI18n($lang?->getLocale())
            ->find();

        foreach ($customerTitles as $customerTitle) {
            $label = $this->labelOf($customerTitle, $lang?->getLocale());

            // The label is the key of the choice: two titles with the same one must both stay.
            if (isset($choices[$label])) {
                $label = \sprintf('%s (%d)', $label, $customerTitle->getId());
            }

            $choices[$label] = (int) $customerTitle->getId();
        }

        return $choices;
    }

    /**
     * The title in the language of the buyer, or else in the default language of the shop, or
     * else in English: some seeded languages name no title.
     */
    private function labelOf(CustomerTitle $customerTitle, ?string $locale): string
    {
        $label = trim((string) $customerTitle->getLong());

        if ('' !== $label) {
            return $label;
        }

        foreach ([Lang::getDefaultLanguage()->getLocale(), 'en_US'] as $fallbackLocale) {
            $customerTitle->setLocale($fallbackLocale);
            $label = trim((string) ($customerTitle->getLong() ?: $customerTitle->getShort()));

            if ('' !== $label) {
                break;
            }
        }

        $customerTitle->setLocale($locale ?? 'en_US');

        return '' !== $label ? $label : '#'.$customerTitle->getId();
    }

    public function getDefaultCustomerTitle(): ?CustomerTitle
    {
        return CustomerTitleQuery::create()
            ->filterByByDefault(1)
            ->findOne();
    }
}
