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

namespace Thelia\Core\Event\OrderReturn;

use Thelia\Core\Event\ActionEvent;
use Thelia\Model\OrderReturn;

/**
 * Carries a return through the actions that create it and move it between statuses.
 */
class OrderReturnEvent extends ActionEvent
{
    protected OrderReturn $orderReturn;

    protected ?int $targetStatusId = null;

    protected ?string $refusalReason = null;

    /**
     * The effective code of the status the return left, set by the status update so the
     * status e-mail can tell an unanswered request that expired from a parcel that never came.
     */
    protected ?string $previousStatusCode = null;

    /**
     * The effective code of the status the caller saw the return in. When set, the status
     * update is refused if the return has moved since: a scheduled run that read a request
     * never expires a return the merchant accepted in the meantime.
     */
    protected ?string $expectedStatusCode = null;

    /**
     * What the merchant says came back, per return line id. Read by the
     * ORDER_RETURN_RECEIVE listener, ignored everywhere else.
     *
     * @var array<int, array{quantity: float, condition?: ?string, resellable?: bool}>
     */
    protected array $receivedLines = [];

    public function __construct(OrderReturn $orderReturn)
    {
        $this->orderReturn = $orderReturn;
    }

    public function getOrderReturn(): OrderReturn
    {
        return $this->orderReturn;
    }

    /**
     * @return $this
     */
    public function setOrderReturn(OrderReturn $orderReturn): self
    {
        $this->orderReturn = $orderReturn;

        return $this;
    }

    public function getTargetStatusId(): ?int
    {
        return $this->targetStatusId;
    }

    /**
     * @return $this
     */
    public function setTargetStatusId(?int $targetStatusId): self
    {
        $this->targetStatusId = $targetStatusId;

        return $this;
    }

    /**
     * @return array<int, array{quantity: float, condition?: ?string, resellable?: bool}>
     */
    public function getReceivedLines(): array
    {
        return $this->receivedLines;
    }

    /**
     * @param array<int, array{quantity: float, condition?: ?string, resellable?: bool}> $receivedLines
     *
     * @return $this
     */
    public function setReceivedLines(array $receivedLines): self
    {
        $this->receivedLines = $receivedLines;

        return $this;
    }

    public function getRefusalReason(): ?string
    {
        return $this->refusalReason;
    }

    /**
     * @return $this
     */
    public function setRefusalReason(?string $refusalReason): self
    {
        $this->refusalReason = $refusalReason;

        return $this;
    }

    public function getPreviousStatusCode(): ?string
    {
        return $this->previousStatusCode;
    }

    /**
     * @return $this
     */
    public function setPreviousStatusCode(?string $previousStatusCode): self
    {
        $this->previousStatusCode = $previousStatusCode;

        return $this;
    }

    public function getExpectedStatusCode(): ?string
    {
        return $this->expectedStatusCode;
    }

    /**
     * @return $this
     */
    public function setExpectedStatusCode(?string $expectedStatusCode): self
    {
        $this->expectedStatusCode = $expectedStatusCode;

        return $this;
    }
}
