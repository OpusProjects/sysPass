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

use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Crypt\Ports\SessionKeyService;
use Exception;
use SP\Application\Application;
use SP\Domain\Crypt\Hash;
use SP\Domain\Core\Events\Event;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Common\Services\ServiceException;
use SP\Application\Config\Ports\ConfigService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Crypt\Dtos\UpdateMasterPassRequest;
use SP\Application\Crypt\Ports\MasterPassService;
use SP\Application\Crypt\Services\MasterPass;
use SP\Domain\Core\Exceptions\InvalidArgumentException;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Infrastructure\Adapter\In\Web\Controllers\SimpleControllerBase;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\SimpleControllerHelper;

use function SP\__u;
use function SP\processException;

/**
 * Class SaveController
 */
final class SaveController extends SimpleControllerBase
{

    public function __construct(
        Application                        $application,
        SimpleControllerHelper             $simpleControllerHelper,
        private readonly MasterPassService $masterPassService,
        private readonly ConfigService     $configService,
        private readonly SessionKeyService $sessionKeyService
    ) {
        parent::__construct($application, $simpleControllerHelper);
    }

    /**
     * @return ActionResponse
     * @throws NoSuchItemException
     * @throws ServiceException
     * @throws ConstraintException
     * @throws QueryException
     * @throws Exception
     */    #[Action(ResponseType::JSON)]
    public function saveAction(): ActionResponse
    {
        $currentMasterPass = $this->request->analyzeEncrypted('current_masterpass');
        $newMasterPass = $this->request->analyzeEncrypted('new_masterpass');
        $newMasterPassR = $this->request->analyzeEncrypted('new_masterpass_repeat');
        $confirmPassChange = $this->request->analyzeBool('confirm_masterpass_change', false);
        $noAccountPassChange = $this->request->analyzeBool('no_account_change', false);


        if (!$this->masterPassService->checkUserUpdateMPass($this->session->getUserData()->lastUpdateMPass ?? 0)) {
            // Nothing is changed here. Said as a success, a second change in the same session was
            // taken as done, with the password that was not set.
            return ActionResponse::warning(__u('Please, restart the session for update it'));
        }

        if (empty($newMasterPass) || empty($currentMasterPass)) {
            return ActionResponse::error(__u('Master password not entered'));
        }

        if ($confirmPassChange === false) {
            return ActionResponse::error(__u('The password update must be confirmed'));
        }

        if ($newMasterPass === $currentMasterPass) {
            return ActionResponse::error(__u('Passwords are the same'));
        }

        if ($newMasterPass !== $newMasterPassR) {
            return ActionResponse::error(__u('Master passwords do not match'));
        }

        // Asked here as well as in the rotation, because the "hash only" option below never
        // reaches it.
        try {
            MasterPass::assertLongEnough($newMasterPass);
        } catch (InvalidArgumentException $e) {
            return ActionResponse::error($e->getMessage(), $e->getHint());
        }

        if (!$this->masterPassService->checkMasterPassword($currentMasterPass)) {
            return ActionResponse::error(__u('The current master password does not match'));
        }

        if (!$this->config->getConfigData()->isMaintenance()) {
            return ActionResponse::warning(
                __u('Maintenance mode not enabled'),
                __u('Please, enable it to avoid unwanted behavior from other sessions')
            );
        }

        if ($this->config->getConfigData()->isDemoEnabled()) {
            return ActionResponse::warning(__u('Ey, this is a DEMO!!'));
        }

        if (!$noAccountPassChange) {
            $request = new UpdateMasterPassRequest(
                $currentMasterPass,
                $newMasterPass,
                $this->configService->getByParam(MasterPass::PARAM_MASTER_PASS_HASH),
            );

            $this->eventDispatcher->notify(new Event('update.masterPassword.start', $this));

            $this->masterPassService->changeMasterPassword($request);
            $this->useInThisSession($newMasterPass);

            $this->eventDispatcher->notify(new Event('update.masterPassword.end', $this));

            return ActionResponse::ok(__u('Master password updated'), __u('Please, restart the session to update it'));
        } else {
            $this->eventDispatcher->notify(new Event('update.masterPassword.hash', $this));

            $this->masterPassService->updateConfig(Hash::hashKey($newMasterPass));
            $this->useInThisSession($newMasterPass);

            return ActionResponse::ok(
                __u('Master password updated'),
                [__u('No accounts updated, only hash'), __u('Please, restart the session to update it')]
            );
        }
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

    /**
     * Give this session the new master password
     *
     * It is the one that goes on after the change, with the maintenance mode still on, and what it
     * encrypts next has to be readable: accounts that are imported, or a temporary password.
     */
    private function useInThisSession(string $masterPass): void
    {
        try {
            $this->sessionKeyService->saveSessionKey($masterPass, $this->session);
        } catch (CryptException $e) {
            // The change is done. The message asks for a new session, which gets the new one too.
            processException($e);
        }
    }
}
