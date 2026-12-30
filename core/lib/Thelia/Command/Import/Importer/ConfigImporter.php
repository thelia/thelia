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

namespace Thelia\Command\Import\Importer;

use Thelia\Command\Import\AbstractDemoImporter;
use Thelia\Command\Import\DemoImportContext;
use Thelia\Core\Content\Slot\NativeContentSlotResolver;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Consent;
use Thelia\Model\ConsentQuery;
use Thelia\Model\CountryQuery;

final class ConfigImporter extends AbstractDemoImporter
{
    public function priority(): int
    {
        return 140;
    }

    public function description(): string
    {
        return 'Store configuration';
    }

    public function import(DemoImportContext $context): void
    {
        ConfigQuery::write('store_name', 'Thelia');
        ConfigQuery::write('store_description', 'E-commerce solution based on Symfony');
        ConfigQuery::write('store_email', 'contact@thelia.net');
        ConfigQuery::write('store_address1', '5 rue Rochon');
        ConfigQuery::write('store_zipcode', '63000');
        ConfigQuery::write('store_city', 'Clermont-Ferrand');
        ConfigQuery::write('store_country', (string) CountryQuery::create()->findOneByIsoalpha2('FR')?->getId());
        ConfigQuery::write('store_phone', '+(33)444053102');
        ConfigQuery::write('information_folder_id', $context->foldersByTitle['Information']->getId());

        // The header of the demo shop: the blog folder, then the about page.
        ConfigQuery::write(
            NativeContentSlotResolver::HEADER_MENU_ITEMS_CONFIG,
            \sprintf(
                'folder:%d,content:%d',
                $context->foldersByTitle['Blog']->getId(),
                $context->contentsByTitle['About us']->getId(),
            ),
        );

        $termsContentId = $context->contentsByTitle['Terms and Conditions']->getId();

        // Deprecated: the consent below is where the terms are read from. Still written
        // for the themes that read the setting itself.
        ConfigQuery::write('terms_conditions_content_id', $termsContentId);

        // The box the buyer ticks at the payment step points at the terms the demo shop
        // actually publishes, rather than at nothing.
        ConsentQuery::create()
            ->findOneByCode(Consent::CODE_TERMS_AND_CONDITIONS)
            ?->setContentId($termsContentId)
            ->save();
    }
}
