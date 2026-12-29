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

namespace Thelia\Action;

use Propel\Runtime\Propel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Thelia\Core\Event\Currency\CurrencyCreateEvent;
use Thelia\Core\Event\Currency\CurrencyDeleteEvent;
use Thelia\Core\Event\Currency\CurrencyUpdateEvent;
use Thelia\Core\Event\Currency\CurrencyUpdateRateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Event\UpdatePositionEvent;
use Thelia\Core\Translation\Translator;
use Thelia\CurrencyConverter\CurrencyConverter;
use Thelia\CurrencyConverter\Exception\CurrencyNotFoundException;
use Thelia\Domain\Pricing\DefaultCurrencySwitch;
use Thelia\Log\Tlog;
use Thelia\Math\Number;
use Thelia\Model\Currency as CurrencyModel;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Map\CurrencyTableMap;
use Thelia\Model\Map\CustomerGroupProductPriceTableMap;
use Thelia\Model\Map\ProductPriceTableMap;
use Thelia\Model\Map\SaleUnitProductPriceTableMap;
use Thelia\Model\Map\SubscriptionPlanPriceTableMap;

class Currency extends BaseAction implements EventSubscriberInterface
{
    public function __construct(
        protected CurrencyConverter $currencyConverter,
        protected DefaultCurrencySwitch $defaultCurrencySwitch = new DefaultCurrencySwitch(),
    ) {
    }

    /**
     * Create a new currencyuration entry.
     */
    public function create(CurrencyCreateEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        $currency = new CurrencyModel();

        $isDefault = 0 === CurrencyQuery::create()->count() ? 1 : 0;

        $currency

            ->setLocale($event->getLocale())
            ->setName($event->getCurrencyName())
            ->setSymbol($event->getSymbol())
            ->setFormat($event->getFormat())
            ->setRate($event->getRate())
            ->setCode(strtoupper((string) $event->getCode()))
            ->setIsocodeNumeric($event->getIsocodeNumeric())
            ->setByDefault($isDefault)
            ->save();

        $event->setCurrency($currency);
    }

    /**
     * Change a currency.
     */
    public function update(CurrencyUpdateEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        if (null === $currency = CurrencyQuery::create()->findPk($event->getCurrencyId())) {
            return;
        }
        $currency
            ->setLocale($event->getLocale())
            ->setName($event->getCurrencyName())
            ->setSymbol($event->getSymbol())
            ->setFormat($event->getFormat())
            ->setRate($event->getRate())
            ->setCode(strtoupper((string) $event->getCode()))
            ->setIsocodeNumeric($event->getIsocodeNumeric())
            ->save();

        $event->setCurrency($currency);
    }

    /**
     * Set the default currency.
     */
    public function setDefault(CurrencyUpdateEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        if (null === $currency = CurrencyQuery::create()->findPk($event->getCurrencyId())) {
            return;
        }

        $connection = Propel::getWriteConnection(CurrencyTableMap::DATABASE_NAME);
        $connection->transaction(function () use ($event, $currency, $connection): void {
            $previousDefault = CurrencyQuery::create()->filterByByDefault(true)->findOne($connection);

            if (0 !== (int) $event->getIsDefault() && null !== $previousDefault && $previousDefault->getId() !== $currency->getId()) {
                $this->defaultCurrencySwitch->prepare($previousDefault, $currency, $connection);
                $currency->reload(false, $connection);
            }

            // Reset default status
            CurrencyQuery::create()->filterByByDefault(true)->update(['ByDefault' => false], $connection);

            $currency
                ->setVisible($event->getVisible())
                ->setByDefault($event->getIsDefault())
                ->save($connection);
        });

        // The prices and the rates were written past the models already loaded, and the default
        // currency is read once.
        CurrencyModel::resetDefaultCurrencyCache();
        CurrencyTableMap::clearInstancePool();
        ProductPriceTableMap::clearInstancePool();
        SaleUnitProductPriceTableMap::clearInstancePool();
        CustomerGroupProductPriceTableMap::clearInstancePool();
        SubscriptionPlanPriceTableMap::clearInstancePool();

        // Update rates when setting a new default currency
        if (0 !== $event->getIsDefault()) {
            $updateRateEvent = new CurrencyUpdateRateEvent();

            $dispatcher->dispatch($updateRateEvent, TheliaEvents::CURRENCY_UPDATE_RATES);
        }

        $event->setCurrency($currency);
    }

    public function setVisible(CurrencyUpdateEvent $event): void
    {
        if (null !== ($currency = CurrencyQuery::create()->findPk($event->getCurrencyId())) && !$currency->getByDefault()) {
            $currency->setVisible($event->getVisible())->save();
        }
    }

    /**
     * Delete a currencyuration entry.
     */
    public function delete(CurrencyDeleteEvent $event, $eventName, EventDispatcherInterface $dispatcher): void
    {
        if (null === ($currency = CurrencyQuery::create()->findPk($event->getCurrencyId()))) {
            return;
        }
        if ($currency->getByDefault()) {
            throw new \RuntimeException(Translator::getInstance()->trans('It is not allowed to delete the default currency'));
        }

        $currency->delete();

        $event->setCurrency($currency);
    }

    public function updateRates(CurrencyUpdateRateEvent $event): void
    {
        if (null === $defaultCurrency = CurrencyQuery::create()->findOneByByDefault(true)) {
            throw new \RuntimeException('Unable to find a default currency, please define a default currency.');
        }

        $defaultCurrency->setRate(1)->save();

        $currencies = CurrencyQuery::create()->filterByByDefault(false);
        $baseValue = new Number('1');

        /** @var CurrencyModel $currency */
        foreach ($currencies as $currency) {
            try {
                $rate = $this->currencyConverter
                    ->from($defaultCurrency->getCode())
                    ->to($currency->getCode())
                    ->convert($baseValue);

                $currency->setRate($rate->getNumber(-1))->save();
            } catch (CurrencyNotFoundException) {
                Tlog::getInstance()->addError(
                    \sprintf('Unable to find exchange rate for currency %s, ID %d', $currency->getCode(), $currency->getId()),
                );
                $event->addUndefinedRate($currency->getId());
            }
        }
    }

    /**
     * Changes position, selecting absolute ou relative change.
     */
    public function updatePosition(UpdatePositionEvent $event, string $eventName, EventDispatcherInterface $dispatcher): void
    {
        $this->genericUpdatePosition(CurrencyQuery::create(), $event, $dispatcher);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TheliaEvents::CURRENCY_CREATE => ['create', 128],
            TheliaEvents::CURRENCY_UPDATE => ['update', 128],
            TheliaEvents::CURRENCY_DELETE => ['delete', 128],
            TheliaEvents::CURRENCY_SET_DEFAULT => ['setDefault', 128],
            TheliaEvents::CURRENCY_SET_VISIBLE => ['setVisible', 128],
            TheliaEvents::CURRENCY_UPDATE_RATES => ['updateRates', 128],
            TheliaEvents::CURRENCY_UPDATE_POSITION => ['updatePosition', 128],
        ];
    }
}
