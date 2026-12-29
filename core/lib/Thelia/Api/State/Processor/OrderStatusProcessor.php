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

namespace Thelia\Api\State\Processor;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Propel\Runtime\ActiveQuery\Criteria;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Api\Bridge\Propel\State\PropelPersistProcessor;
use Thelia\Api\Resource\OrderStatus as OrderStatusResource;
use Thelia\Core\Event\OrderStatus\OrderStatusDeleteEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Translation\Translator;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;

/**
 * Keeps the rules of the back office on the status writes: a status the shop installs keeps its
 * code and its protection, and deleting goes through the action that refuses a status in use.
 */
final readonly class OrderStatusProcessor implements ProcessorInterface
{
    public function __construct(
        private PropelPersistProcessor $persistProcessor,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (!$data instanceof OrderStatusResource) {
            return $data;
        }

        if ($operation instanceof DeleteOperationInterface) {
            $this->delete((int) $uriVariables['id']);

            return null;
        }

        $this->keepTheRulesOfTheStatus($data, isset($uriVariables['id']) ? (int) $uriVariables['id'] : null);

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }

    private function keepTheRulesOfTheStatus(OrderStatusResource $data, ?int $id): void
    {
        $stored = null === $id ? null : OrderStatusQuery::create()->findPk($id);

        if (null !== $id && !$stored instanceof OrderStatus) {
            return;
        }

        $data->setProtectedStatus((bool) $stored?->getProtectedStatus());

        if ($stored?->getProtectedStatus()) {
            $data->setCode((string) $stored->getCode());
            $data->setEquivalentCode(null);

            return;
        }

        $this->refuseABlankOrTakenCode($data, $stored);

        if (null === $stored && null === $data->getPosition()) {
            $data->setPosition((int) OrderStatusQuery::create()->orderByPosition(Criteria::DESC)->findOne()?->getPosition() + 1);
        }

        $equivalentCode = $data->getEquivalentCode();

        if ('' === $equivalentCode) {
            $data->setEquivalentCode(null);
        } elseif (null !== $equivalentCode && !\in_array($equivalentCode, OrderStatus::CANONICAL_CODES, true)) {
            throw new UnprocessableEntityHttpException(Translator::getInstance()->trans('%code is not a canonical order status code.', ['%code' => $equivalentCode]));
        }
    }

    private function refuseABlankOrTakenCode(OrderStatusResource $data, ?OrderStatus $stored): void
    {
        // A write that does not send the code keeps the stored one.
        $code = isset($data->code) ? $data->getCode() : (string) $stored?->getCode();

        if ('' === trim($code)) {
            throw new UnprocessableEntityHttpException('An order status needs a code.');
        }

        $sameCode = OrderStatusQuery::create()->filterByCode($code);

        if (null !== $stored) {
            $sameCode->filterById($stored->getId(), Criteria::NOT_EQUAL);
        }

        if ($sameCode->exists()) {
            throw new UnprocessableEntityHttpException(Translator::getInstance()->trans('This code is already used.'));
        }
    }

    private function delete(int $id): void
    {
        try {
            $this->eventDispatcher->dispatch(new OrderStatusDeleteEvent($id), TheliaEvents::ORDER_STATUS_DELETE);
        } catch (\Exception $exception) {
            // The action refuses a protected or used status with a plain exception; anything else is a failure.
            if (\Exception::class !== $exception::class) {
                throw $exception;
            }

            throw new ConflictHttpException($exception->getMessage(), $exception);
        }
    }
}
