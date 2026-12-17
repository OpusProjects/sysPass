<?php
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2024, Rubén Domínguez nuxsmin@$syspass.org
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

namespace SP\Infrastructure\Adapter\In\Web\Controllers;

use LogicException;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Application\Application;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Application\Config\Ports\ConfigFileService;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\PhpExtensionCheckerService;
use SP\Domain\Core\UI\ThemeInterface;
use SP\Domain\Http\Ports\RequestService;
use SP\Infrastructure\Adapter\In\Web\Controllers\Traits\WebControllerTrait;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\SimpleControllerHelper;

/**
 * Class SimpleControllerBase
 */
abstract class SimpleControllerBase
{
    use WebControllerTrait;

    protected readonly EventDispatcherInterface   $eventDispatcher;
    protected readonly ConfigFileService          $config;
    protected readonly SessionContext             $session;
    protected readonly ThemeInterface             $theme;
    protected readonly AclInterface               $acl;
    protected readonly RequestService             $request;
    protected readonly PhpExtensionCheckerService $extensionChecker;
    protected readonly ConfigDataInterface        $configData;
    protected readonly UriContextInterface        $uriContext;

    /**
     * @throws SessionTimeout
     */
    public function __construct(
        Application $application,
        SimpleControllerHelper $simpleControllerHelper
    ) {
        $context = $application->getContext();

        if (!$context instanceof SessionContext) {
            // As in ControllerBase: the web module always binds a session-backed context, so this is
            // only reachable if that wiring is ever broken.
            throw new LogicException(sprintf('%s requires a session-backed context', static::class));
        }

        $this->theme = $simpleControllerHelper->getTheme();
        $this->router = $simpleControllerHelper->getRouter();
        $this->acl = $simpleControllerHelper->getAcl();
        $this->request = $simpleControllerHelper->getRequest();
        $this->extensionChecker = $simpleControllerHelper->getExtensionChecker();
        $this->uriContext = $simpleControllerHelper->getUriContext();
        $this->config = $application->getConfig();
        $this->configData = $this->config->getConfigData();
        $this->eventDispatcher = $application->getEventDispatcher();
        $this->session = $context;
        $this->setup = true;

        if (method_exists($this, 'initialize')) {
            $this->initialize();
        }
    }

    /**
     * Checks
     *
     * @throws SPException
     * @throws SessionTimeout
     */
    protected function checks(): void
    {
        if ($this->session->isLoggedIn() === false || $this->session->getAuthCompleted() !== true) {
            $this->handleSessionTimeout();

            throw new SessionTimeout();
        }
    }

    /**
     * Check whether access to the module/page is allowed.
     *
     * @throws UnauthorizedPageException
     */
    protected function checkAccess(int $action): void
    {
        if (!$this->acl->checkUserAccess($action) && !$this->session->getUserData()->isAdminApp) {
            throw new UnauthorizedPageException(type: SPException::INFO);
        }
    }
}
