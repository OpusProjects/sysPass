<?php

declare(strict_types=1);

/**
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

namespace SP\Application\Auth\Services;

use SP\Domain\Auth\Services\LoginStatus;
use SP\Domain\Auth\Services\AuthException;
use SP\Application\Application;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Application\Auth\Ports\LoginMasterPassService;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Application\Crypt\Ports\TemporaryMasterPassService;
use SP\Domain\Http\Ports\RequestService;
use SP\Application\Security\Ports\TrackService;
use SP\Domain\User\Dtos\UserDto;
use SP\Application\User\Ports\UserMasterPassService;
use SP\Domain\User\Services\UserMasterPassStatus;
use SP\Domain\Core\Exceptions\NoSuchItemException;

use function SP\__u;

/**
 * Class LoginMasterPass
 */
final class LoginMasterPass extends LoginBase implements LoginMasterPassService
{
    public function __construct(
        Application $application,
        TrackService $trackService,
        RequestService $request,
        private readonly UserMasterPassService $userMasterPassService,
        private readonly TemporaryMasterPassService $temporaryMasterPassService,
    ) {
        parent::__construct($application, $trackService, $request);
    }

    /**
     * @inheritDoc
     */
    public function loadMasterPass(UserLoginDto $userLoginDto, UserDto $userDto): void
    {
        $masterPass = $this->request->analyzeEncrypted('mpass');
        $oldPass = $this->request->analyzeEncrypted('oldpass');

        if ($masterPass) {
            $this->loadTyped($masterPass, $this->withStoredLogin($userLoginDto, $userDto), $userDto->id);
        } elseif ($oldPass) {
            $this->loadUsingOld($oldPass, $userLoginDto, $userDto);
        } else {
            $this->loadCurrent($userLoginDto, $userDto);
        }
    }

    /**
     * Loads the master password typed in the form, which is either the real one or a temporary one
     *
     * After a change everybody is asked for the master password and told that there is a new one, so
     * the new one has to be accepted. It goes first: the attempts of a temporary password are
     * limited, and the people typing the real one would have used them up.
     *
     * @throws AuthException
     * @throws ServiceException
     */
    private function loadTyped(string $typed, UserLoginDto $userLoginDto, int $userId): void
    {
        try {
            if (!$this->updateWith($typed, $userLoginDto, $userId)
                && !$this->updateWithTemporary($typed, $userLoginDto, $userId)
            ) {
                $this->eventDispatcher->notify(new Event('login.masterPass', $this, EventMessage::build()->addDescription(__u('Wrong master password'))));

                $this->addTracking();

                throw AuthException::info(__u('Wrong master password'), null, LoginStatus::INVALID_MASTER_PASS->value);
            }

            $this->eventDispatcher->notify(new Event('login.masterPass', $this, EventMessage::build()->addDescription(__u('Master password updated'))));
        } catch (NoSuchItemException | CryptException $e) {
            throw ServiceException::error(
                'Internal error',
                __u('Please check out the event log for more details'),
                Service::STATUS_INTERNAL_ERROR,
                $e
            );
        }
    }

    /**
     * Stores the user's copy of a master password, when it is the right one
     *
     * @throws ServiceException
     */
    private function updateWith(string $masterPass, UserLoginDto $userLoginDto, int $userId): bool
    {
        return $this->userMasterPassService
                   ->updateOnLogin($masterPass, $userLoginDto, $userId)
                   ->getUserMasterPassStatus() === UserMasterPassStatus::Ok;
    }

    /**
     * The same, with the master password that a temporary one gives
     *
     * @throws CryptException
     * @throws NoSuchItemException
     * @throws ServiceException
     */
    private function updateWithTemporary(string $key, UserLoginDto $userLoginDto, int $userId): bool
    {
        if (!$this->temporaryMasterPassService->checkKey($key)) {
            return false;
        }

        $this->eventDispatcher->notify(new Event('login.masterPass.temporary', $this, EventMessage::build()->addDescription(__u('Using temporary password'))));

        return $this->updateWith($this->temporaryMasterPassService->getUsingKey($key), $userLoginDto, $userId);
    }

    /**
     * @throws AuthException
     * @throws ServiceException
     */
    private function loadUsingOld(string $oldPass, UserLoginDto $userLoginDto, UserDto $userDataDto): void
    {
        $userMasterPassDto = $this->userMasterPassService->updateFromOldPass($oldPass, $userLoginDto, $userDataDto);

        if ($userMasterPassDto->getUserMasterPassStatus() !== UserMasterPassStatus::Ok) {
            $this->eventDispatcher->notify(new Event('login.masterPass', $this, EventMessage::build()->addDescription(__u('Wrong master password'))));

            $this->addTracking();

            throw AuthException::info(__u('Wrong master password'), null, LoginStatus::INVALID_MASTER_PASS->value);
        }

        $this->eventDispatcher->notify(new Event('login.masterPass', $this, EventMessage::build()->addDescription(__u('Master password updated'))));
    }

    /**
     * @throws AuthException
     * @throws ServiceException
     */
    private function loadCurrent(UserLoginDto $userLoginDto, UserDto $userDataDto): void
    {
        $userMasterPassDto = $this->userMasterPassService->load($userLoginDto, $userDataDto);

        switch ($userMasterPassDto->getUserMasterPassStatus()) {
            case UserMasterPassStatus::CheckOld:
                throw AuthException::info(
                    __u('Your previous password is needed'),
                    null,
                    LoginStatus::OLD_PASS_REQUIRED->value
                );
            case UserMasterPassStatus::NotSet:
            case UserMasterPassStatus::Changed:
            case UserMasterPassStatus::Invalid:
                $this->addTracking();

                throw AuthException::info(
                    __u('The Master Password either is not saved or is wrong'),
                    null,
                    LoginStatus::INVALID_MASTER_PASS->value
                );
            case UserMasterPassStatus::Ok:
                // Its key may have been made with the login as it was typed another day. Make it with
                // the stored one, which every way of typing it can find.
                if ($userLoginDto->getLoginUser() !== $userDataDto->login
                    && $userMasterPassDto->getClearMasterPass() !== null
                ) {
                    $this->userMasterPassService->updateOnLogin(
                        $userMasterPassDto->getClearMasterPass(),
                        $this->withStoredLogin($userLoginDto, $userDataDto),
                        $userDataDto->id
                    );
                }

                $this->eventDispatcher->notify(new Event('login.masterPass', $this, EventMessage::build()->addDescription(__u('Master password loaded'))));
                break;
        }
    }

    /**
     * The same sign-in under the login the user is stored with, whatever its capitalisation was
     */
    private function withStoredLogin(UserLoginDto $userLoginDto, UserDto $userDto): UserLoginDto
    {
        return new UserLoginDto($userDto->login ?? $userLoginDto->getLoginUser(), $userLoginDto->getLoginPass());
    }
}
