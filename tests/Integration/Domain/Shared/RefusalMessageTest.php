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

namespace Thelia\Tests\Integration\Domain\Shared;

use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Company\Exception\InvalidCompanyDataException;
use Thelia\Domain\OrderReturn\Exception\ReturnNotAllowedException;
use Thelia\Domain\OrderReturn\Exception\ReturnRequestConflictException;
use Thelia\Domain\Pricing\PriceList\Import\PriceListImportException;
use Thelia\Domain\Pricing\Rule\Exception\InvalidCatalogPriceRuleException;
use Thelia\Domain\Purchasing\Exception\NoSupplierToOrderFromException;
use Thelia\Model\LangQuery;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * The refusals a customer or a merchant reads as they are thrown come out in their language.
 */
final class RefusalMessageTest extends ActionIntegrationTestCase
{
    public function testTheRefusalsAreWordedInTheLanguageOfTheirReader(): void
    {
        // The translator reads the language of the shop session before its own locale.
        $session = $this->getService(RequestStack::class)->getMainRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $previousLang = $session->getLang();
        $lang = LangQuery::create()->findOneByLocale('fr_FR');
        self::assertNotNull($lang);
        $session->setLang($lang);

        try {
            $messages = [
                (new ReturnNotAllowedException('This order cannot be used for a return.'))->getMessage(),
                (new ReturnNotAllowedException('The return is no longer "%expected" but "%actual".', parameters: ['%expected' => 'requested', '%actual' => 'accepted']))->getMessage(),
                (new ReturnRequestConflictException(ReturnRequestConflictException::MESSAGE))->getMessage(),
                (new InvalidCompanyDataException('A company needs a name of 255 characters at most.'))->getMessage(),
                (new InvalidCatalogPriceRuleException('A catalog price rule needs a title.'))->getMessage(),
                (new PriceListImportException('The file is empty.'))->getMessage(),
                NoSupplierToOrderFromException::forSaleElement(12)->getMessage(),
            ];
        } finally {
            $session->setLang($previousLang);
        }

        self::assertSame(
            [
                'Cette commande ne peut pas faire l\'objet d\'un retour.',
                'Le retour n\'est plus au statut "requested" mais au statut "accepted".',
                'Une autre demande est en cours sur cette commande, merci de réessayer.',
                'Une société a besoin d\'un nom de 255 caractères au plus.',
                'Une règle de prix catalogue a besoin d\'un titre.',
                'Le fichier est vide.',
                'La déclinaison #12 n\'a aucun fournisseur à qui commander : rattachez-lui un fournisseur actif auquel vous commandez encore avant de choisir la commande au fournisseur à chaque vente.',
            ],
            $messages,
        );
    }
}
