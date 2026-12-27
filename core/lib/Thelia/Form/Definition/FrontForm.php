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

namespace Thelia\Form\Definition;

/**
 * Class FrontForm.
 *
 * @author Franck Allimant <franck@cqfdev.fr>
 */
final class FrontForm
{
    public const string ADDRESS_CREATE = 'thelia.front.address.create';
    public const string ADDRESS_UPDATE = 'thelia.front.address.update';
    public const string CART_ADD = 'thelia.cart.add';
    public const string CONTACT = 'thelia.front.contact';
    public const string COUPON_CONSUME = 'thelia.order.coupon';
    public const string CUSTOMER_LOGIN = 'thelia.front.customer.login';
    public const string CUSTOMER_LOST_PASSWORD = 'thelia.front.customer.lostpassword';
    public const string CUSTOMER_RESET_PASSWORD = 'thelia.front.customer.resetpassword';
    public const string CUSTOMER_CREATE = 'thelia.front.customer.create';
    public const string CUSTOMER_PROFILE_UPDATE = 'thelia.front.customer.profile.update';
    public const string CUSTOMER_PASSWORD_UPDATE = 'thelia.front.customer.password.update';
    public const string NEWSLETTER = 'thelia.front.newsletter';
    public const string NEWSLETTER_UNSUBSCRIBE = 'thelia.front.newsletter.unsubscribe';
    public const string ORDER_DELIVER = 'thelia.order.delivery';
    public const string ORDER_PAYMENT = 'thelia.order.payment';
}
