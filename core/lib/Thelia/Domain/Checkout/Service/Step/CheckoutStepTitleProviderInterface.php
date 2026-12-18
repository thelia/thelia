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

namespace Thelia\Domain\Checkout\Service\Step;

/**
 * Implemented by a step provider that names its step, so that the back office lists it by
 * a title and not by its code.
 *
 * The synchronisation writes these titles for the step it creates, and for a step whose
 * row exists without a wording in one of these languages; a wording already written, by
 * a merchant or by an earlier synchronisation, is never replaced.
 *
 * Optional on purpose: a provider that gives none is still created and listed by its
 * code, as before.
 */
interface CheckoutStepTitleProviderInterface
{
    /**
     * The title of the step by locale, for instance `['en_US' => 'Gift message', 'fr_FR' => 'Message cadeau']`.
     *
     * @return array<string, string>
     */
    public function titles(): array;
}
