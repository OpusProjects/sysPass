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

namespace SP\Infrastructure\Adapter\In\Web\Controllers\ConfigEncryption;

use SP\Application\Application;
use SP\Domain\Crypt\Hash;
use SP\Domain\Crypt\Ports\SessionKeyService;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Domain\Core\Exceptions\SPException;
use SP\Application\Crypt\Ports\MasterPassService;
use SP\Infrastructure\Adapter\In\Web\Controllers\SimpleControllerBase;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\SimpleControllerHelper;

use function SP\__u;

/**
 * Class RefreshController
 */
final class RefreshController extends SimpleControllerBase
{
    public function __construct(
        Application                        $application,
        SimpleControllerHelper             $simpleControllerHelper,
        private readonly MasterPassService $masterPassService,
        private readonly SessionKeyService $sessionKeyService
    ) {
        parent::__construct($application, $simpleControllerHelper);
    }

    /**
     * Refresh master password hash
     *
     * @return ActionResponse
     * @throws ConstraintException
     * @throws CryptException
     * @throws QueryException
     */
    #[Action(ResponseType::JSON)]
    public function refreshAction(): ActionResponse
    {
        if ($this->config->getConfigData()->isDemoEnabled()) {
            return ActionResponse::warning(__u('Ey, this is a DEMO!!'));
        }

        $masterPass = $this->sessionKeyService->getSessionKey($this->session);

        // A session from before a change holds the old one, and its hash would lock everybody out.
        if (!$this->masterPassService->checkMasterPassword($masterPass)) {
            return ActionResponse::error(
                __u('The current master password does not match'),
                __u('Please, restart the session to update it')
            );
        }

        $this->masterPassService->updateHash(Hash::hashKey($masterPass));

        $this->eventDispatcher->notify(new Event('refresh.masterPassword.hash', $this, EventMessage::build()->addDescription(__u('Master password hash updated'))));

        return ActionResponse::ok(__u('Master password hash updated'));
    }

    /**
     * @return void
     * @throws SessionTimeout
     * @throws UnauthorizedPageException
     * @throws SPException
     */
    protected function initialize(): void
    {
        $this->checks();
        $this->checkAccess(AclActionsInterface::CONFIG_CRYPT);
    }
}
