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

namespace Thelia\Domain\Reporting\Mailing;

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\SaleUnit\Access\AdminSaleUnitScope;
use Thelia\Log\Tlog;
use Thelia\Model\AdminLogQuery;
use Thelia\Model\AdminQuery;
use Thelia\Model\ReportMailing;

/**
 * A report holds the figures of the whole shop, which an administrator restricted to some sale
 * units may not send. A mailing records no author: the administration log does, one entry each
 * time the back office saves it. The mailing last saved by a restricted administrator is not sent
 * until an administrator who is not restricted saves it again.
 *
 * A mailing whose entry was purged from the log, or whose author no longer exists, has no known
 * author and is sent.
 */
final readonly class ReportMailingAuthorGuard
{
    private const string SAVED_LOG_MESSAGE = 'Scheduled report % saved';

    public function __construct(private AdminSaleUnitScope $saleUnitScope)
    {
    }

    /**
     * @throws ReportMailingRefusedException when its author is restricted to some sale units
     */
    public function assertMaySend(ReportMailing $mailing): void
    {
        $entry = AdminLogQuery::create()
            ->filterByResource(AdminResources::EXPORT)
            ->filterByResourceId((int) $mailing->getId())
            ->filterByAction([AccessManager::CREATE, AccessManager::UPDATE], Criteria::IN)
            ->filterByMessage(self::SAVED_LOG_MESSAGE, Criteria::LIKE)
            ->orderById(Criteria::DESC)
            ->findOne();
        $author = null === $entry ? null : AdminQuery::create()->findOneByLogin((string) $entry->getAdminLogin());

        if (null === $author || !$this->saleUnitScope->isRestricted($author)) {
            return;
        }

        Tlog::getInstance()->addWarning(\sprintf('Report mailing #%d is not sent: the administrator who saved it is restricted to some sale units.', (int) $mailing->getId()));

        throw new ReportMailingRefusedException(Translator::getInstance()->trans('This report holds the figures of the whole shop and was saved by an administrator restricted to some sale units: an administrator who is not restricted must save it again.'));
    }
}
