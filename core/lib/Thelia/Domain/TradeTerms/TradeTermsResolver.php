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

namespace Thelia\Domain\TradeTerms;

use Propel\Runtime\Propel;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Domain\Company\Service\CompanyMembershipReader;
use Thelia\Domain\Customer\Service\CustomerGroupResolver;
use Thelia\Model\Customer;
use Thelia\Model\Map\TradeTermsTableMap;
use Thelia\Model\TradeTermsQuery;

/**
 * The trade terms that apply to a customer: the one set that answers for them, never a blend.
 *
 * A set applies when it is on and assigned to the customer, to their company or to their
 * customer group. The rank is the priority of the set, the smallest first, as for the price
 * lists; a tie goes to the set assigned to the customer, then to the one assigned to their
 * company, then to the one assigned to their group, then to the oldest set. A visitor, a guest
 * account and an account not stored yet have no terms of their own: a guest row is reusable by
 * e-mail, which proves no belonging anywhere.
 *
 * The customer is an argument, never read from the security context, which holds nobody in a
 * console command. The group and the company are read back from the database, as the price
 * lists and the company accounts read them. The answer is kept for the request: a caller that
 * changes the assignments of a customer in the same request calls {@see forget()}.
 */
final class TradeTermsResolver implements ResetInterface
{
    /** @var array<int, ApplicableTradeTerms|null> */
    private array $memo = [];

    /** whether the shop has a set of terms turned on, read once for the request: a shop with none costs a customer one statement, not three */
    private ?bool $shopHasActiveTerms = null;

    public function __construct(
        private readonly CustomerGroupResolver $customerGroupResolver,
        private readonly CompanyMembershipReader $companyMembershipReader,
    ) {
    }

    public function for(?Customer $customer): ?ApplicableTradeTerms
    {
        if (null === $customer || $customer->isNew() || 1 === (int) $customer->getIsGuest() || (int) $customer->getId() <= 0) {
            return null;
        }

        $customerId = (int) $customer->getId();

        if (!\array_key_exists($customerId, $this->memo)) {
            $this->memo[$customerId] = false === $this->shopHasActiveTerms() ? null : $this->read(
                $customerId,
                $this->customerGroupResolver->groupIdOf($customer),
                $this->companyMembershipReader->membershipOf($customerId)?->companyId ?? 0,
            );
        }

        return $this->memo[$customerId];
    }

    public function forget(int $customerId): void
    {
        unset($this->memo[$customerId]);
        $this->shopHasActiveTerms = null;
        $this->customerGroupResolver->forget($customerId);
        $this->companyMembershipReader->forget($customerId);
    }

    public function reset(): void
    {
        $this->memo = [];
        $this->shopHasActiveTerms = null;
    }

    private function shopHasActiveTerms(): bool
    {
        return $this->shopHasActiveTerms ??= TradeTermsQuery::create()->filterByActive(1)->exists();
    }

    private function read(int $customerId, int $groupId, int $companyId): ?ApplicableTradeTerms
    {
        $statement = Propel::getConnection(TradeTermsTableMap::DATABASE_NAME)->prepare(
            'SELECT terms.id AS id,
                    MIN(CASE WHEN assignment.customer_id = :ranked_customer_id THEN 0
                             WHEN assignment.company_id = :ranked_company_id THEN 1
                             ELSE 2 END) AS origin_rank
             FROM `trade_terms` terms
             INNER JOIN `trade_terms_assignment` assignment ON assignment.trade_terms_id = terms.id
             WHERE terms.active = 1
               AND (assignment.customer_id = :customer_id
                    OR assignment.company_id = :company_id
                    OR assignment.customer_group_id = :group_id)
             GROUP BY terms.id, terms.priority
             ORDER BY terms.priority ASC, origin_rank ASC, terms.id ASC
             LIMIT 1'
        );
        $statement->execute([
            'ranked_customer_id' => $customerId,
            'ranked_company_id' => $companyId,
            'customer_id' => $customerId,
            'company_id' => $companyId,
            'group_id' => $groupId,
        ]);

        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        if (false === $row) {
            return null;
        }

        $terms = TradeTermsQuery::create()->filterById((int) $row['id'])->findOne();

        if (null === $terms) {
            return null;
        }

        return new ApplicableTradeTerms($terms, match ((int) $row['origin_rank']) {
            0 => TradeTermsOrigin::Customer,
            1 => TradeTermsOrigin::Company,
            default => TradeTermsOrigin::CustomerGroup,
        });
    }
}
