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

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Thelia\Controller\Admin\DocumentFileController;
use Thelia\Controller\Api\RefreshTokenController;
use Thelia\Controller\Front\ContactController;
use Thelia\Controller\Front\DefaultController;
use Thelia\Controller\Front\ExpressCheckoutController;
use Thelia\Controller\Front\ImpersonationController;
use Thelia\Controller\Front\PublicationPreviewController;
use Thelia\Controller\Front\ReportDownloadController;
use Thelia\Core\File\HiddenDocument;
use Thelia\Domain\CMS\Publication\Preview\PublicationPreview;
use Thelia\Domain\Reporting\Mailing\ReportDownloadLinkGenerator;
use Thelia\Domain\Reporting\Mailing\ReportMailStorage;
use Thelia\Domain\Sales\Impersonation\ImpersonationService;

return static function (RoutingConfigurator $routes): void {
    $routes->add('api_front_login_check', '/api/front/login');

    $routes->add('api_admin_login_check', '/api/admin/login');

    $routes->add('api_admin_token_refresh', '/api/admin/token/refresh')
        ->controller([RefreshTokenController::class, 'refreshAdmin'])
        ->methods(['POST']);

    $routes->add('api_front_token_refresh', '/api/front/token/refresh')
        ->controller([RefreshTokenController::class, 'refreshFront'])
        ->methods(['POST']);

    $routes->add('index', '/')
        ->controller([DefaultController::class, 'noAction']);

    // Declared before the theme and module routes: a front-office theme serves its pages
    // through a catch-all that matches any single segment whatever the method, so a route
    // imported after it would never be reached. The GET of the same path stays with the
    // theme, which owns the contact page and its markup.
    $routes->add('contact_submit', '/contact')
        ->controller([ContactController::class, 'send'])
        ->methods(['POST']);

    // The MCP endpoint, served by symfony/mcp-bundle behind the firewall of the MCP tokens. Declared here rather
    // than imported from the bundle (`type: mcp`, what its Flex recipe writes in config/routes/mcp.yaml): the
    // bundle's loader refuses to be imported twice, and the endpoint must exist with or without that file. When
    // the recipe's import is there as well, it answers the same path with the same controller. GET is kept for
    // the answer 405: the server opens no stream.
    $routes->add('thelia_mcp', '/api/mcp')
        ->controller('mcp.server.default.controller::handle')
        ->methods(['GET', 'POST', 'DELETE']);

    // The preview of a content or a folder whatever its publication state, for an
    // administrator or whoever holds the signed link the back office hands out.
    $routes->add(PublicationPreview::ROUTE, '/preview/{type}/{id}')
        ->controller(PublicationPreviewController::class)
        ->requirements(['type' => 'content|folder', 'id' => '\d+'])
        ->methods(['GET']);

    // The file of a document for an administrator. Owned by the core, which hands the address
    // out for a hidden document whatever the back-office theme is.
    $routes->add(HiddenDocument::ADMIN_ROUTE, '/admin/document/{type}/{id}/file')
        ->controller(DocumentFileController::class)
        ->requirements(['type' => implode('|', HiddenDocument::TYPES), 'id' => '\d+'])
        ->methods(['GET']);

    // The file of a report e-mailed as a link, for whoever holds the signed link of the
    // e-mail. Declared before the theme routes, like the preview above.
    $routes->add(ReportDownloadLinkGenerator::ROUTE, '/report-download/{file}')
        ->controller(ReportDownloadController::class)
        ->requirements(['file' => ReportMailStorage::FILE_PATTERN])
        ->methods(['GET']);

    // An administrator acting on behalf of a customer of their portfolio: the signed entry link
    // and the way back. Declared before the theme routes, like the preview above.
    $routes->add(ImpersonationService::START_ROUTE, '/impersonation/start')
        ->controller([ImpersonationController::class, 'start'])
        ->methods(['GET']);

    $routes->add(ImpersonationService::STOP_ROUTE, '/impersonation/stop')
        ->controller([ImpersonationController::class, 'stop'])
        ->methods(['POST']);

    // Owned by the core rather than by each wallet module: this is where the buyer is put
    // in the session and the cart handed to them, and doing that in the wrong order
    // deletes the cart. A module only reads its provider's answer.
    $routes->add('express_checkout_confirm', '/checkout/express/{moduleCode}/confirm')
        ->controller([ExpressCheckoutController::class, 'confirm'])
        ->requirements(['moduleCode' => '[A-Za-z0-9_]+'])
        ->methods(['POST']);

    $routes->add('express_checkout_amount', '/checkout/express/{moduleCode}/amount')
        ->controller([ExpressCheckoutController::class, 'amount'])
        ->requirements(['moduleCode' => '[A-Za-z0-9_]+'])
        ->methods(['POST']);

    $routes->import('.', 'module_attribute');
    $routes->import('.', 'template_attribute');
    $routes->import('.', 'module_xml');
};
