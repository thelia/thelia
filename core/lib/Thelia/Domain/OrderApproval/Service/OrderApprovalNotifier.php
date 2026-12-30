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

namespace Thelia\Domain\OrderApproval\Service;

use Thelia\Core\Template\Helper\FormatService;
use Thelia\Domain\Catalog\Quantity\LineQuantityFormatter;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalCharges;
use Thelia\Domain\OrderApproval\DTO\OrderApprovalLineView;
use Thelia\Domain\OrderApproval\OrderApprovalStatus;
use Thelia\Domain\OrderApproval\Rule\OrderApprovalTrigger;
use Thelia\Mailer\Exception\EmailNotSentException;
use Thelia\Mailer\MailerFactory;
use Thelia\Model\Customer;
use Thelia\Model\OrderApprovalRequest;

/**
 * The three e-mails of a request, each in the language of the account it is sent to:
 *
 * - `order_approval_requested`, to every approver of the company, once the cart is frozen;
 * - `order_approval_decided`, to the buyer who asked, once the request is accepted, rejected,
 *   expired or closed by the shop; an acceptance carries the signed link that rebuilds the cart;
 * - `order_approval_reminder`, to every approver, before the request expires.
 *
 * None of them carries a link that decides: the approvers get the address of the screen of the
 * request, behind the sign-in. A mail that cannot leave is logged by the mailer and never
 * breaks the decision that asked for it; only the reminder is told, so that it can try again.
 */
final readonly class OrderApprovalNotifier
{
    public const string REQUESTED = 'order_approval_requested';
    public const string DECIDED = 'order_approval_decided';
    public const string REMINDER = 'order_approval_reminder';

    public function __construct(
        private MailerFactory $mailer,
        private OrderApprovalApprovers $approvers,
        private OrderApprovalLinks $links,
        private OrderApprovalLineInspector $lineInspector,
        private OrderApprovalExpiry $expiry,
        private FormatService $format,
        private OrderApprovalReasons $reasons,
        private LineQuantityFormatter $lineQuantity = new LineQuantityFormatter(),
    ) {
    }

    /**
     * @return int the number of approvers mailed
     */
    public function requestToApprovers(OrderApprovalRequest $request, string $messageCode = self::REQUESTED): int
    {
        $approvers = $this->approvers->of($request);

        if ([] === $approvers) {
            return 0;
        }

        $lines = $this->lineInspector->linesOf($request);

        foreach ($approvers as $approver) {
            $this->mailer->sendEmailToCustomer($messageCode, $approver, $this->approverParameters($request, $lines, $approver));
        }

        return \count($approvers);
    }

    /**
     * Reminds the approvers of a request, except the ones already reached, and tells which of the
     * others the mail left for. With a mail queue, a queued mail has left: the queue retries it.
     *
     * @param list<int> $reachedIds
     *
     * @return array{reached: list<int>, missed: int}
     */
    public function remindApprovers(OrderApprovalRequest $request, array $reachedIds = []): array
    {
        $approvers = array_filter(
            $this->approvers->of($request),
            static fn (Customer $approver): bool => !\in_array((int) $approver->getId(), $reachedIds, true),
        );
        $reached = [];
        $missed = 0;

        if ([] !== $approvers) {
            $lines = $this->lineInspector->linesOf($request);

            foreach ($approvers as $approver) {
                try {
                    $this->mailer->sendEmailToCustomerOrFail(self::REMINDER, $approver, $this->approverParameters($request, $lines, $approver));
                    $reached[] = (int) $approver->getId();
                } catch (EmailNotSentException) {
                    // Logged where it was raised.
                    ++$missed;
                }
            }
        }

        return ['reached' => $reached, 'missed' => $missed];
    }

    public function decisionToRequester(OrderApprovalRequest $request): void
    {
        $requester = $request->getRequester();

        if (!$requester instanceof Customer) {
            return;
        }

        $locale = $requester->getCustomerLang()->getLocale();
        $status = $this->expiry->statusOf($request);
        $accepted = OrderApprovalStatus::Accepted === $status;

        $this->mailer->sendEmailToCustomer(self::DECIDED, $requester, [
            ...$this->commonParameters($request, $this->lineInspector->linesOf($request), $locale),
            'status' => $status->value,
            'reason' => $request->getDecisionReason(),
            'decided_by_shop' => null !== $request->getDecidedByAdminId(),
            'decided_by_name' => null !== $request->getDecidedByAdminId() ? null : $this->nameOf($request->getDecidedByCustomer()),
            'resume_url' => $accepted ? $this->links->resumeUrl($request) : null,
            'resume_link_lifetime_hours' => $accepted ? OrderApprovalLinks::RESUME_LINK_LIFETIME_HOURS : null,
            'approval_url' => $this->links->viewUrl($request),
        ]);
    }

    /**
     * @param list<OrderApprovalLineView> $lines
     *
     * @return array<string, mixed>
     */
    private function approverParameters(OrderApprovalRequest $request, array $lines, Customer $approver): array
    {
        return [
            ...$this->commonParameters($request, $lines, $approver->getCustomerLang()->getLocale()),
            'approver_name' => trim($approver->getFirstname().' '.$approver->getLastname()),
            'approval_url' => $this->links->viewUrl($request),
        ];
    }

    /**
     * @param list<OrderApprovalLineView> $lines
     *
     * @return array<string, mixed>
     */
    private function commonParameters(OrderApprovalRequest $request, array $lines, string $locale): array
    {
        $currencyId = (int) $request->getCurrencyId();
        $requester = $request->getRequester();
        $charges = OrderApprovalCharges::of($request, $lines);
        $triggers = $this->reasons->of($request, $locale);
        $saleElements = $this->lineQuantity->saleElementsOf(array_map(static fn (OrderApprovalLineView $line): ?int => $line->productSaleElementsId, $lines));
        // An amount of zero is not a line of the order: it is left out.
        $amount = fn (?string $value): ?string => null === $value || OrderApprovalAmount::isZero($value)
            ? null
            : $this->format->price($value, $currencyId, $locale);

        return [
            'approval_request_id' => (int) $request->getId(),
            'company_name' => (string) $request->getCompany()?->getName(),
            'requester_name' => $this->nameOf($requester),
            'requester_email' => $requester?->getEmail(),
            'total' => $this->format->price(OrderApprovalAmount::normalize($request->getTotalAmount()), $currencyId, $locale),
            'currency_code' => (string) $request->getCurrency()?->getCode(),
            'postage' => $amount($charges->deliveryAmount),
            'discount' => $amount(OrderApprovalAmount::normalize($request->getDiscount())),
            'gift_wrapping' => $amount($charges->giftWrappingAmount),
            'gift_wrapping_title' => $charges->giftWrappingTitle,
            'triggers' => array_map(static fn (OrderApprovalTrigger $trigger): string => $trigger->message, $triggers),
            'trigger_codes' => array_map(static fn (OrderApprovalTrigger $trigger): string => $trigger->code, $triggers),
            'buyer_comment' => $request->getBuyerComment(),
            'created_at' => $this->format->date($request->getCreatedAt(), null, 'datetime', $locale),
            'expires_at' => $this->format->date($request->getExpiresAt(), null, 'datetime', $locale),
            'lines' => array_map(fn (OrderApprovalLineView $line): array => [
                'title' => $line->title,
                'product_ref' => $line->productRef,
                'quantity' => $this->lineQuantity->format($line->quantity, $saleElements[(int) $line->productSaleElementsId] ?? null, $locale),
                'unit_price' => $this->format->price($line->frozenTaxedUnitPrice, $currencyId, $locale),
                'total' => $this->format->price($line->frozenTaxedTotal, $currencyId, $locale),
            ], $lines),
        ];
    }

    private function nameOf(?Customer $customer): ?string
    {
        return null === $customer ? null : trim($customer->getFirstname().' '.$customer->getLastname());
    }
}
