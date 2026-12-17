<?php

declare(strict_types=1);
/**
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2023, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace SP\Infrastructure\Adapter\In\Web\Controllers\Helpers;

use SP\Infrastructure\Bootstrap\Router;
use SP\Domain\Core\PhpExtensionCheckerService;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Bootstrap\RouteContextData;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\UI\ThemeInterface;
use SP\Domain\Http\Ports\RequestService;

/**
 * Class SimpleControllerHelper
 */
final readonly class SimpleControllerHelper
{

    public function __construct(
        private ThemeInterface      $theme,
        private Router               $router,
        private AclInterface        $acl,
        private RequestService      $request,
        private PhpExtensionCheckerService $extensionChecker,
        private UriContextInterface $uriContext,
        private RouteContextData    $routeContextData
    ) {
    }

    public function getTheme(): ThemeInterface
    {
        return $this->theme;
    }

    public function getRouter(): Router
    {
        return $this->router;
    }

    public function getAcl(): AclInterface
    {
        return $this->acl;
    }

    public function getRequest(): RequestService
    {
        return $this->request;
    }

    public function getExtensionChecker(): PhpExtensionCheckerService
    {
        return $this->extensionChecker;
    }

    public function getUriContext(): UriContextInterface
    {
        return $this->uriContext;
    }

    public function getRouteContextData(): RouteContextData
    {
        return $this->routeContextData;
    }
}
