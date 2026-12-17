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

use SP\Domain\Auth\Providers\Browser\BrowserAuthService;
use SP\Application\Auth\Ports\LoginTotpService;
use SP\Domain\Auth\Services\LoginStatus;
use SP\Domain\Auth\Services\AuthException;
use SP\Application\Application;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Auth\Dtos\LoginResponseDto;
use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Application\Auth\Ports\LoginAuthHandlerService;
use SP\Application\Auth\Ports\LoginMasterPassService;
use SP\Application\Auth\Ports\LoginService;
use SP\Application\Auth\Ports\LoginUserService;
use SP\Domain\Auth\Providers\AuthProviderService;
use SP\Domain\Auth\Providers\AuthResult;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\InvalidArgumentException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\LanguageInterface;
use SP\Domain\Http\Ports\RequestService;
use SP\Application\Security\Ports\TrackService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Application\User\Ports\UserProfileService;
use SP\Application\User\Ports\UserService;
use SP\Domain\Core\Exceptions\NoSuchItemException;

use function SP\__u;
use function SP\logger;

/**
 * Class Login
 */
final class Login extends LoginBase implements LoginService
{
    private readonly UserLoginDto $userLoginDto;

    /**
     * @throws InvalidArgumentException
     */
    public function __construct(
        Application $application,
        TrackService $trackService,
        RequestService $request,
        private readonly AuthProviderService $authProviderService,
        private readonly LanguageInterface $language,
        private readonly UserService $userService,
        private readonly LoginUserService $loginUserService,
        private readonly LoginMasterPassService $loginMasterPassService,
        private readonly UserProfileService $userProfileService,
        private readonly LoginAuthHandlerService $loginAuthHandlerService,
        private readonly LoginTotpService $loginTotpService,
        private readonly BrowserAuthService $browserAuthService
    ) {
        parent::__construct($application, $trackService, $request);

        $this->userLoginDto = new UserLoginDto();
    }

    /**
     * @inheritDoc
     *
     * @return LoginResponseDto
     * @throws AuthException
     */
    public function doLogin(?string $from = null): LoginResponseDto
    {
        try {
            $user = $this->request->analyzeString('user');
            $pass = $this->request->analyzeEncrypted('pass');

            // Nothing is typed when the web server already knows who it is, and the form is sent on
            // its own. An empty form was refused before anybody asked the web server.
            if (empty($user) && empty($pass) && $this->config->getConfigData()->isAuthBasicAutoLoginEnabled()) {
                $user = $this->browserAuthService->getServerAuthLogin();
                $pass = $this->browserAuthService->getServerAuthPass();
            }

            if (empty($user) || empty($pass)) {
                $this->addTracking();

                throw AuthException::info(__u('Wrong login'), __FUNCTION__, LoginStatus::INVALID_LOGIN->value);
            }

            $this->userLoginDto->setLoginUser($user);
            $this->userLoginDto->setLoginPass($pass);

            $this->checkTracking();

            $userDataDto = $this->authProviderService->doAuth($this->userLoginDto, [$this, 'handleAuthResponse']);

            if ($userDataDto === null) {
                throw ServiceException::error(
                    __u('Internal error'),
                    __u('Authoritative provider didn\'t return the user\'s data')
                );
            }

            // The second factor before anything that acts on the password: the next check hands over
            // a link to set a new one, and the master password is re-keyed below on the strength of
            // it. A disabled user goes no further, so there is nothing to ask them for.
            $totpProof = $userDataDto->isDisabled ? null : $this->loginTotpService->check($userDataDto);

            $checkUser = $this->loginUserService->checkUser($userDataDto);

            if ($checkUser->getStatus() !== LoginStatus::PASS) {
                return $checkUser;
            }

            $this->loginMasterPassService->loadMasterPass($this->userLoginDto, $userDataDto);

            // Spent last, once nothing else can refuse: see LoginTotp.
            $recoveryCodes = $totpProof === null
                ? []
                : $this->loginTotpService->consume($userDataDto->id, $totpProof);

            $this->setUserSession($userDataDto);
            $this->loadUserPreferences();

            return new LoginResponseDto(LoginStatus::OK, $this->getUriForRoute($from ?? 'index'), $recoveryCodes);
        } catch (ServiceException $e) {
            throw AuthException::from($e);
        } finally {
            // The attempt is decided either way: a failure has recorded itself by now.
            $this->releaseTracking();
        }
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    private function setUserSession(UserDto $userDataDto): void
    {
        try {
            $this->userService->updateLastLoginById($userDataDto->id);

//        if ($this->context->getTrasientKey(UserMasterPass::SESSION_MASTERPASS_UPDATED)) {
//            $this->context->setTrasientKey('user_master_pass_last_update', time());
//        }

            // Regenerate the session ID as the user becomes authenticated to prevent
            // session fixation. Guarded so CLI/test contexts (no active session) are a no-op.
            // CryptSession::reKey() regenerates the ID while keeping $_SESSION intact and
            // re-encrypting the vault under the new seed; fall back to the bare PHP call
            // if the context is not a SessionContext or the vault has not been set yet.
            if (session_status() === PHP_SESSION_ACTIVE) {
                if ($this->context instanceof SessionContext && $this->sessionKeyService !== null) {
                    try {
                        $this->sessionKeyService->reKey($this->context);
                    } catch (CryptException $e) {
                        logger($e->getMessage());
                        session_regenerate_id(true);
                    }
                } else {
                    session_regenerate_id(true);
                }
            }

            $this->context->setUserData($userDataDto);
            $this->context->setUserProfile(
                $this->userProfileService
                    ->getById($userDataDto->userProfileId ?? 0)
                    ->hydrate(ProfileData::class) ?? new ProfileData()
            );
            $this->context->setLocale($userDataDto->preferences?->getLang() ?? 'en_US');

            $this->eventDispatcher->notify(new Event('login.session.load', $this, EventMessage::build()->addDetail(__u('User'), $userDataDto->login)));
        } catch (ConstraintException | NoSuchItemException | QueryException $e) {
            throw ServiceException::from($e);
        }
    }

    private function loadUserPreferences(): void
    {
        $this->language->setLanguage(true);

        if ($this->context instanceof SessionContext) {
            $this->context->setAuthCompleted(true);
        }

        $this->eventDispatcher->notify(new Event('login.preferences.load', $this));
    }

    /**
     * @inheritDoc
     *
     * @throws AuthException
     */
    public function handleAuthResponse(AuthResult $authResult): void
    {
        $authType = $authResult->getAuthType()->value;

        if (method_exists($this->loginAuthHandlerService, $authType)) {
            $authData = $authResult->getAuthData();

            $this->loginAuthHandlerService->{$authType}($authData, $this->userLoginDto);
        }
    }
}
