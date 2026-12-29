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

namespace Thelia\Tests\Integration\OrderApproval;

use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\OrderApproval\Service\OrderApprovalReader;
use Thelia\Model\LangQuery;
use Thelia\Model\OrderApprovalRequest;

/**
 * The reasons of a request are read in the language of the reader, not in the one the buyer paid in.
 */
final class OrderApprovalReasonLanguageTest extends OrderApprovalTestCase
{
    public function testTheScreenOfTheRequestTellsTheReasonInTheLanguageOfItsReader(): void
    {
        $request = $this->requestOfAFrenchBuyer();

        self::assertStringStartsWith('Cette commande de 300,00', $this->reasonReadIn('fr_FR', $request));
        self::assertMatchesRegularExpression('/^This order of \D*300\.00\D* exceeds the \D*200\.00\D* your company allows for a single order\.$/u', $this->reasonReadIn('en_US', $request));
    }

    public function testTheReasonOfAModuleIsToldAsItWasWritten(): void
    {
        $request = $this->requestOfAFrenchBuyer();
        $request->setTriggerReasons('[{"code": "acme.friday", "message": "Pas le vendredi", "details": {}}]')->save($this->getPropelConnection());

        self::assertSame('Pas le vendredi', $this->reasonReadIn('en_US', $request));
    }

    private function requestOfAFrenchBuyer(): OrderApprovalRequest
    {
        [$buyer] = $this->buyerAndApprover();
        $request = $this->submit($this->readyCart($buyer, '300'), $buyer);
        $reason = json_decode((string) $request->getTriggerReasons(), true, flags: \JSON_THROW_ON_ERROR)[0];
        $reason['message'] = 'Cette commande de 300,00 € dépasse les 200,00 € que votre société autorise pour une seule commande.';
        $request->setTriggerReasons(json_encode([$reason], \JSON_THROW_ON_ERROR))->save($this->getPropelConnection());

        return $request;
    }

    private function reasonReadIn(string $locale, OrderApprovalRequest $request): string
    {
        $session = static::getContainer()->get('request_stack')->getCurrentRequest()?->getSession();
        self::assertInstanceOf(Session::class, $session);
        $session->setLang(LangQuery::create()->findOneByLocale($locale) ?? self::fail('No language in '.$locale));

        return $this->getService(OrderApprovalReader::class)->view((int) $request->getId())->triggers[0]->message;
    }
}
