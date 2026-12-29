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

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Thelia\Api\Bridge\Propel\State\PropelPersistProcessor;
use Thelia\Api\Resource\TagElement as TagElementResource;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Model\TagElement;

/**
 * A tag names its customer by a bare number, so the portfolio of a sales representative is asked
 * here before the attachment is written.
 */
final readonly class TagElementProcessor implements ProcessorInterface
{
    public function __construct(
        private PropelPersistProcessor $persistProcessor,
        private PortfolioResolver $portfolio,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof TagElementResource
            && $this->mayNameACustomer($data->getElementKey())
            && !$this->portfolio->reaches($data->getElementId())
        ) {
            throw new NotFoundHttpException('Customer not found.');
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }

    /**
     * The column ignores the case, the accents and the trailing spaces of the key: "Customér" is read
     * as a customer. A key out of plain ASCII is held to the portfolio rather than compared.
     */
    private function mayNameACustomer(string $elementKey): bool
    {
        return TagElement::ELEMENT_KEY_CUSTOMER === strtolower(rtrim($elementKey))
            || 1 === preg_match('/[^\x20-\x7E]/', $elementKey);
    }
}
