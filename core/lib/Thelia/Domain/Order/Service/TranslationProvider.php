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

namespace Thelia\Domain\Order\Service;

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Model\AttributeAvI18n;
use Thelia\Model\AttributeAvI18nQuery;
use Thelia\Model\AttributeI18n;
use Thelia\Model\AttributeI18nQuery;
use Thelia\Model\Lang;
use Thelia\Model\ProductI18n;
use Thelia\Model\TaxRuleI18n;
use Thelia\Tools\I18n;

class TranslationProvider
{
    /** @var array<string, mixed> */
    private array $cache = [];

    public function getProductTranslation(string $locale, int $productId): ProductI18n
    {
        $key = "product:$locale:$productId";

        return $this->cache[$key] ??= I18n::forceI18nRetrieving($locale, 'Product', $productId);
    }

    public function getTaxRuleTranslation(string $locale, int $taxRuleId): TaxRuleI18n
    {
        $key = "taxrule:$locale:$taxRuleId";

        return $this->cache[$key] ??= I18n::forceI18nRetrieving($locale, 'TaxRule', $taxRuleId);
    }

    public function getAttributeTranslation(string $locale, int $attributeId): AttributeI18n
    {
        $key = "attribute:$locale:$attributeId";

        return $this->cache[$key] ??= $this->titledTranslation(AttributeI18nQuery::create()->filterById($attributeId), $locale)
            ?? (new AttributeI18n())->setId($attributeId)->setTitle('DEFAULT TITLE');
    }

    public function getAttributeAvTranslation(string $locale, int $attributeAvId): AttributeAvI18n
    {
        $key = "attributeav:$locale:$attributeAvId";

        return $this->cache[$key] ??= $this->titledTranslation(AttributeAvI18nQuery::create()->filterById($attributeAvId), $locale)
            ?? (new AttributeAvI18n())->setId($attributeAvId)->setTitle('DEFAULT TITLE');
    }

    /**
     * The translation in the asked language or else the default one, or else any language it
     * has a title in: a translation may exist without a title, which an order line cannot be
     * written with.
     */
    private function titledTranslation(AttributeI18nQuery|AttributeAvI18nQuery $translations, string $locale): AttributeI18n|AttributeAvI18n|null
    {
        foreach ([$locale, Lang::getDefaultLanguage()->getLocale()] as $candidate) {
            $translation = (clone $translations)->filterByLocale($candidate)->findOne();

            if (null !== $translation && '' !== (string) $translation->getTitle()) {
                return $translation;
            }
        }

        return $translations->filterByTitle('', Criteria::GREATER_THAN)->orderByLocale()->findOne();
    }
}
