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
use Thelia\Domain\Report\ReportQuery;

/**
 * Class CustomerExport.
 *
 * @author Benjamin Perche <bperche@openstudio.fr>
 * @author Jérôme Billiras <jbilliras@openstudio.fr>
 * @author Florian Bernard <fbernard@openstudio.fr>
 */
class CustomerExport extends JsonFileAbstractExport implements CustomerPortfolioScopedExportInterface, ResourceRestrictedExportInterface
{
    public const FILE_NAME = 'customer';

    protected array $orderAndAliases = [
        'customer_ref' => 'ref',
        'customer_title_i18n_long' => 'title',
        'customer_firstname' => 'first_name',
        'customer_lastname' => 'last_name',
        'customer_email' => 'email',
        'customer_discount' => 'discount',
        'customer_group_code' => 'customer_group',
        'customer_group_i18n_title' => 'customer_group_title',
        'newsletter_subscribed' => 'is_registered_to_newsletter',
        'customer_created_at' => 'sign_up_date',
        'address_company' => 'company',
        'address_address1' => 'address1',
        'address_address2' => 'address2',
        'address_address3' => 'address3',
        'address_zipcode' => 'zipcode',
        'address_city' => 'city',
        'country_i18n_title' => 'country',
        'address_phone' => 'phone',
        'address_cellphone' => 'cellphone',
    ];

    /** The administrator whose customer portfolio bounds the file (none: every customer). */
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
        $locale = $this->language->getLocale();

        $con = Propel::getConnection();
        $query = 'SELECT
                        customer.ref as "customer_ref",
                        customer_title_i18n.long as "customer_title_i18n_long",
                        customer.firstname as "customer_firstname",
                        customer.lastname as "customer_lastname",
                        customer.email as "customer_email",
                        customer.discount as "customer_discount",
                        customer_group.code as "customer_group_code",
                        customer_group_i18n.title as "customer_group_i18n_title",
                        address.company as "address_company",
                        address.address1 as "address_address1",
                        address.address2 as "address_address2",
                        address.address3 as "address_address3",
                        address.zipcode as "address_zipcode",
                        address.city as "address_city",
                        country_i18n.title as "country_i18n_title",
                        IF(newsletter.id IS NULL, 0, 1) as "newsletter_subscribed",
                        address.phone as "address_phone",
                        address.cellphone as "address_cellphone",
                        customer.created_at as "customer_created_at"
                    FROM customer
                    LEFT JOIN customer_title_i18n ON customer.title_id = customer_title_i18n.id AND customer_title_i18n.locale = :locale
                    LEFT JOIN customer_group ON customer.customer_group_id = customer_group.id
                    LEFT JOIN customer_group_i18n ON customer_group.id = customer_group_i18n.id AND customer_group_i18n.locale = :locale
                    LEFT JOIN address ON address.id = (SELECT MIN(address_pick.id) FROM address address_pick WHERE address_pick.customer_id = customer.id AND address_pick.is_default = 1)
                    LEFT JOIN country_i18n ON address.country_id = country_i18n.id AND country_i18n.locale = :locale
                    LEFT JOIN newsletter ON newsletter.email = customer.email AND newsletter.unsubscribed = 0
                    WHERE '.ReportQuery::portfolioCondition('customer.id', $this->portfolioOfAdminId).'
                    ORDER BY customer.id';
        $stmt = $con->prepare($query);
        $stmt->bindValue('locale', $locale);
        $stmt->execute();

        return $this->getDataJsonCache($stmt, 'customer');
    }
}
