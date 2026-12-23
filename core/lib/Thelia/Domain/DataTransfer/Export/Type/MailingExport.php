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

namespace Thelia\Domain\DataTransfer\Export\Type;

use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\Propel;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\DataTransfer\Export\CustomerPortfolioScopedExportInterface;
use Thelia\Domain\DataTransfer\Export\JsonFileAbstractExport;
use Thelia\Domain\DataTransfer\Export\ResourceRestrictedExportInterface;
use Thelia\Domain\Sales\Service\PortfolioResolver;

/**
 * Class MailingExport.
 *
 * @author Jérôme Billiras <jbilliras@openstudio.fr>
 * @author Florian Bernard <fbernard@openstudio.fr>
 */
class MailingExport extends JsonFileAbstractExport implements CustomerPortfolioScopedExportInterface, ResourceRestrictedExportInterface
{
    public const FILE_NAME = 'mailing';

    protected array $orderAndAliases = [
        'newsletter_id' => 'Identifier',
        'newsletter_email' => 'Email',
        'newsletter_firstname' => 'FirstName',
        'newsletter_lastname' => 'LastName',
        'newsletter_locale' => 'Locale',
    ];

    /** The administrator whose customer portfolio bounds the file (none: every subscriber). */
    private ?int $portfolioOfAdminId = null;

    public function restrictToPortfolioOf(?int $adminId): void
    {
        $this->portfolioOfAdminId = $adminId;
    }

    public function requiredResource(): string
    {
        return AdminResources::CUSTOMER;
    }

    protected function getData(): array|string|ModelCriteria
    {
        $con = Propel::getConnection();
        // A subscriber is not tied to a customer: a sales representative gets the addresses of
        // the customers of their portfolio only, an unrestricted administrator every subscriber.
        $customerIds = null === $this->portfolioOfAdminId ? null : (new PortfolioResolver())->customerIdsSubqueryForAdminId($this->portfolioOfAdminId);
        $portfolioCondition = null === $customerIds ? '' : ' AND newsletter.email IN (SELECT customer.email FROM customer WHERE customer.id IN ('.$customerIds.'))';
        $query = 'SELECT
                        newsletter.id as "newsletter_id",
                        newsletter.email as "newsletter_email",
                        newsletter.firstname as "newsletter_firstname",
                        newsletter.lastname as "newsletter_lastname",
                        newsletter.locale as "newsletter_locale"
                    FROM newsletter
                    WHERE newsletter.unsubscribed = 0'.$portfolioCondition;
        $stmt = $con->prepare($query);
        $stmt->execute();

        return $this->getDataJsonCache($stmt, 'mailing');
    }
}
