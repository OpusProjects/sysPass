<?php

namespace SP\Infrastructure\Adapter\In\Api\Controllers\PublicLink;

use SP\Domain\Account\Models\PublicLink;
use SP\Infrastructure\Bootstrap\Router;
use SP\Application\Application;
use SP\Application\Api\Ports\ApiService;
use SP\Application\Account\Ports\PublicLinkService;
use SP\Domain\Core\Acl\AclInterface;
use SP\Infrastructure\Adapter\In\Api\Controllers\ControllerBase;
use SP\Infrastructure\Adapter\In\Api\Controllers\Help\PublicLinkHelp;

abstract class PublicLinkBase extends ControllerBase
{
    protected PublicLinkService $publicLinkService;

    public function __construct(
        Application       $application,
        Router            $router,
        ApiService        $apiService,
        AclInterface      $acl,
        PublicLinkService $publicLinkService
    ) {
        parent::__construct($application, $router, $apiService, $acl);
        $this->publicLinkService = $publicLinkService;

        $this->apiService->setHelpClass(PublicLinkHelp::class);
    }

    /**
     * A link without the sealed account in it, and with its uses as a list
     *
     * @return array<string, mixed>
     */
    protected static function withoutVault(PublicLink $publicLink): array
    {
        $useInfo = $publicLink->getUseInfo();
        $uses = empty($useInfo) ? [] : @unserialize($useInfo, ['allowed_classes' => false]);

        return ['useInfo' => is_array($uses) ? $uses : []] + $publicLink->toArray(null, ['data', 'useInfo'], true);
    }
}
