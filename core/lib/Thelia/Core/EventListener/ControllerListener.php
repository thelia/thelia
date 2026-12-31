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

namespace Thelia\Core\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Thelia\Controller\Admin\BaseAdminController;
use Thelia\Core\HttpFoundation\Request as TheliaRequest;
use Thelia\Core\Security\SecurityContext;
use Thelia\Core\TheliaHttpKernel;
use Thelia\Core\Translation\Translator;
use Thelia\Exception\AdminAccessDenied;

/**
 * Class ControllerListener.
 *
 * @author Manuel Raynaud <manu@raynaud.io>
 */
class ControllerListener
{
    public function __construct(protected SecurityContext $securityContext)
    {
    }

    #[AsEventListener(event: KernelEvents::CONTROLLER, priority: 128)]
    public function adminFirewall(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        if (!$request instanceof TheliaRequest || true === $request->attributes->get(TheliaHttpKernel::IGNORE_THELIA_VIEW, false)) {
            return;
        }
        $controller = $event->getController();
        // An invokable controller is the object itself, not an [object, method] pair.
        $controllerObject = \is_array($controller) ? $controller[0] : $controller;

        // check if an admin is logged in
        if ($controllerObject instanceof BaseAdminController
            && (false === $this->securityContext->hasAdminUser()
                && '1' !== $event->getRequest()->attributes->get('not-logged'))
        ) {
            throw new AdminAccessDenied(Translator::getInstance()->trans("You're not currently connected to the administration panel. Please log in to access this page"));
        }
    }
}
