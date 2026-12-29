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
use Thelia\Api\Bridge\Propel\State\PropelPersistProcessor;
use Thelia\Api\Resource\Customer as CustomerResource;
use Thelia\Domain\Sales\Service\PortfolioResolver;
use Thelia\Domain\Sales\Service\SalesRepPortfolioService;

/**
 * A customer a sales representative creates joins their portfolio, as in the back office: otherwise
 * the customer they just created would read as absent to them.
 */
final readonly class CustomerAdminCreateProcessor implements ProcessorInterface
{
    public function __construct(
        private PropelPersistProcessor $persistProcessor,
        private PortfolioResolver $portfolio,
        private SalesRepPortfolioService $portfolios,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $created = $this->persistProcessor->process($data, $operation, $uriVariables, $context);

        $administrator = $this->portfolio->currentAdmin();

        if ($created instanceof CustomerResource && null !== $administrator && $this->portfolio->isRestricted($administrator)) {
            $this->portfolios->assignCustomers((int) $administrator->getId(), [(int) $created->getId()]);
        }

        return $created;
    }
}
