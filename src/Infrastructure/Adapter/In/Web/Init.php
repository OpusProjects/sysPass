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

namespace SP\Infrastructure\Adapter\In\Web;

use SP\Application\Config\Ports\ConfigService;
use SP\Application\Crypt\Services\MasterPass;
use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use Exception;
use Throwable;
use LogicException;
use SP\Infrastructure\Bootstrap\Router;
use SP\Application\Application;
use SP\Infrastructure\Context\ContextBase;
use SP\Domain\Core\Exceptions\ContextException;
use SP\Infrastructure\Context\Session;
use SP\Infrastructure\Context\SessionLifecycleHandler;
use SP\Domain\Crypt\Ports\SessionKeyService;
use SP\Infrastructure\HttpModuleBase;
use SP\Infrastructure\ProvidersHelper;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\CsrfHandler;
use SP\Domain\Core\Exceptions\ConfigException;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Core\Exceptions\InitializationException;
use SP\Domain\Core\Exceptions\InvalidArgumentException;
use SP\Domain\Core\Exceptions\NoSuchPropertyException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\LanguageInterface;
use SP\Domain\Core\Ports\AppLockHandler;
use SP\Domain\Http\Adapters\Address;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Http\Providers\Uri;
use SP\Domain\ItemPreset\Models\ItemPreset as ItemPresetModel;
use SP\Domain\ItemPreset\Models\SessionTimeout;
use SP\Domain\ItemPreset\Ports\ItemPresetInterface;
use SP\Application\ItemPreset\Ports\ItemPresetService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\User;
use SP\Application\User\Ports\UserProfileService;
use SP\Application\User\Ports\UserService;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Infrastructure\Database\DatabaseUtil;
use SP\Domain\Core\Exceptions\FileException;
use SP\Infrastructure\Adapter\In\Web\Controllers\Bootstrap\GetEnvironmentController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Error\DatabaseConnectionController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Error\DatabaseErrorController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Error\IndexController as ErrorIndexController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Error\MaintenanceErrorController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Index\IndexController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Install\CheckConnectionController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Install\IndexController as InstallIndexController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Install\InstallController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Items\AccountsUserController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Items\CategoriesController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Items\ClientsController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Items\NotificationsController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Items\TagsController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Login\LoginController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Resource\CssController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Resource\JsController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Upgrade\IndexController as UpgradeIndexController;
use SP\Infrastructure\Adapter\In\Web\Controllers\Upgrade\UpgradeController;

use function SP\logger;
use function SP\processException;

/**
 * Class Init
 */
final class Init extends HttpModuleBase
{
    /**
     * List of controllers that don't need to perform fully initialization
     * like: install/database checks, session/event handlers initialization
     */
    private const PARTIAL_INIT = [
        CssController::class,
        JsController::class,
        InstallController::class,
        InstallIndexController::class,
        CheckConnectionController::class,
        GetEnvironmentController::class,
        // CheckNoticesController and CheckReleaseController used to sit here. Both fetch a URL
        // over the network, and partial initialization skips the session — so the rule that only
        // an administrator may make the application call out could not be applied, and the
        // endpoints answered anybody. They now take the full initialization their guard needs.
        UpgradeIndexController::class,
        UpgradeController::class,
        DatabaseConnectionController::class,
        DatabaseErrorController::class,
        MaintenanceErrorController::class,
        ErrorIndexController::class,
    ];
    /**
     * List of controllers that don't need to update the user's session activity
     */
    private const NO_SESSION_ACTIVITY = [
        AccountsUserController::class,
        CategoriesController::class,
        ClientsController::class,
        NotificationsController::class,
        TagsController::class,
        LoginController::class,
    ];
    /**
     * List of controllers that needs to keep the session opened
     */
    /*
     * InstallIndexController persists the wizard's language choice in the
     * session so bootstrap/getEnvironment serves the JS strings in it.
     */
    private const NO_SESSION_CLOSE = [LoginController::class, InstallIndexController::class];
    /**
     * Routes
     */
    public const  ROUTE_INSTALL                   = 'install';
    public const  ROUTE_ERROR_DATABASE_CONNECTION = 'error/databaseConnection';
    public const  ROUTE_ERROR_MAINTENANCE         = 'error/maintenanceError';
    public const  ROUTE_ERROR_DATABASE            = 'error/databaseError';
    public const  ROUTE_UPGRADE                   = 'upgrade';


    private bool $isIndex = false;

    /**
     * @param ItemPresetService<ItemPresetModel> $itemPresetService
     */
    public function __construct(
        Application                            $application,
        ProvidersHelper                        $providersHelper,
        RequestService                         $request,
        Router                                  $router,
        AppLockHandler $appLock,
        private readonly CsrfHandler           $csrf,
        private readonly LanguageInterface     $language,
        private readonly ItemPresetService     $itemPresetService,
        private readonly DatabaseUtil          $databaseUtil,
        private readonly UserProfileService    $userProfileService,
        private readonly UriContextInterface   $uriContext,
        private readonly UserService           $userService,
        private readonly ConfigService         $configService,
        private readonly ?SessionKeyService    $sessionKeyService = null,
    ) {
        parent::__construct(
            $application,
            $providersHelper,
            $request,
            $router,
            $appLock
        );
    }

    /**
     * Initialize Web App
     *
     * @param string $controller
     *
     * @throws ConstraintException
     * @throws InitializationException
     * @throws NoSuchItemException
     * @throws QueryException
     * @throws SPException
     * @throws ContextException
     * @throws ConfigException
     * @throws FileException
     * @throws EnvironmentIsBrokenException
     */
    public function initialize(string $controller): void
    {
        logger(__METHOD__);

        $this->isIndex = $controller === IndexController::class;

        // PHP refuses to change a session ini setting once a session is active, so this has to
        // happen before the session is started rather than after — where it used to be, it always
        // failed silently and the configured timeout never reached PHP's own collector, which was
        // then free to delete a session file the application still considered valid.
        ini_set('session.gc_maxlifetime', (string)$this->configData->getSessionTimeout());

        $this->context->initialize();

        $isReload = $this->request->checkReload();

        // Reload the configuration if the page is reloaded
        if ($isReload) {
            logger('Browser reload');

            $this->context->setAppStatus(ContextBase::APP_STATUS_RELOADED);
            $this->config->reload();
        }

        // Setup language
        $this->language->setLanguage($isReload);

        // Check whether it is necessary to switch to HTTPS
        $this->redirectToHttpsIfRequired();

        $partialInit = in_array($controller, self::PARTIAL_INIT, true);

        // Initialize event handlers
        $this->initEventHandlers($partialInit);

        if ($partialInit === false) {
            // Checks if sysPass is installed
            if (!$this->checkInstalled()) {
                logger('Not installed', 'ERROR');

                $this->router->response()->redirect($this->getUriFor(self::ROUTE_INSTALL))->send();

                throw new InitializationException('Not installed');
            }

            // Checks if the database is set up
            if (!$this->databaseUtil->checkDatabaseConnection()) {
                logger('Database connection error', 'ERROR');

                $this->router->response()->redirect($this->getUriFor(self::ROUTE_ERROR_DATABASE_CONNECTION))->send();

                throw new InitializationException('Database connection error');
            }

            // Checks if maintenance mode is turned on
            if ($this->checkMaintenanceMode()) {
                logger('Maintenance mode', 'INFO');

                $this->router->response()->redirect($this->getUriFor(self::ROUTE_ERROR_MAINTENANCE))->send();

                throw new InitializationException('Maintenance mode');
            }

            // Checks if the application or its database schema need to be upgraded
            if ($this->checkUpgradeNeeded()) {
                logger('Upgrade needed', 'INFO');

                $this->config->generateUpgradeKey();

                $this->router->response()->redirect($this->getUriFor(self::ROUTE_UPGRADE))->send();

                throw new InitializationException('Upgrade needed');
            }

            // Checks if the database is set up
            if (!$this->databaseUtil->checkDatabaseTables($this->configData->getDbName() ?? '')) {
                logger('Database checking error', 'ERROR');

                $this->router->response()->redirect($this->getUriFor(self::ROUTE_ERROR_DATABASE))->send();

                throw new InitializationException('Database checking error');
            }

            if (!in_array($controller, self::NO_SESSION_ACTIVITY, true)) {
                // Initialize user session context
                $this->initUserSession();

                // A session must not outlive the account it belongs to. The API re-reads the user
                // on every request and refuses a disabled one (`Api::setUserData()`), but the web
                // only ever checked at login, so disabling an account stopped its token at once
                // and left its browser session working. Nothing else caught up with it either:
                // the timeout is measured from the last request, so the session being actively
                // used is precisely the one that never expires — and an account is usually
                // disabled because of what is being done with it right now.
                //
                // Beside the timeout rather than before it, because it is the same question —
                // may this session continue — and it gets the same answer, a restart that lands
                // the user on the login page. The controllers excluded here are the login form
                // itself and the read-only lists behind the pickers; a disabled account is caught
                // on the next page it asks for.
                //
                // The same read then refreshes what the session holds about the user. Everything
                // an authorisation decision reads — `isAdminApp`, `isAdminAcc`, the group, the
                // profile — was copied into the session at login and never looked at again, so
                // revoking somebody's administrator rights, moving them to another group or
                // tightening their profile left the session they were using with the old ones for
                // as long as they kept using it. The API rebuilds all of it from the row on every
                // request (`Api::setupUser()`); this is the web asking the same question.
                if ($this->context->isLoggedIn()) {
                    $user = $this->readSignedInUser();

                    if ($user?->isDisabled() === true) {
                        logger('User disabled; ending session', 'INFO');

                        $this->requireSessionContext()->restart();
                    } elseif ($this->isMasterPasswordOutdated()) {
                        logger('Master password changed; ending session', 'INFO');

                        $this->requireSessionContext()->restart();
                    } elseif ($user !== null) {
                        $this->refreshSignedInUser($user);
                    }
                }
            }

            if ($this->context->isLoggedIn()
                && $this->context->getAppStatus() === ContextBase::APP_STATUS_RELOADED
            ) {
                logger('Reload user profile');

                // Reload the user profile permissions
                $this->context->setUserProfile(
                    $this->userProfileService
                        ->getById($this->context->getUserData()->userProfileId ?? 0)
                        ->hydrate(ProfileData::class) ?? new ProfileData()
                );
            }

            if (!$this->csrf->check()) {
                throw new InitializationException('Invalid request token');
            }

            // Initialize CSRF
            $this->csrf->initialize();
        }

        // Do not keep the PHP's session opened
        if (!in_array($controller, self::NO_SESSION_CLOSE, true)) {
            Session::close();
        }
    }

    /**
     * Checks that the application is installed
     * This function checks whether the application is installed. If it is not, it redirects to the installer.
     */
    private function checkInstalled(): bool
    {
        return $this->configData->isInstalled()
               && $this->router->request()->query->get('r') !== 'install/index';
    }

    private function getUriFor(string $route): string
    {
        return (new Uri($this->uriContext->getWebRoot()))->addParam('r', $route)->getUri();
    }

    /**
     * Initialize the user session
     *
     * @throws SPException
     */
    /**
     * The signed-in user as the database has them now, or null when that cannot be read.
     *
     * A read that fails leaves the session alone: this runs on every request of every session, and
     * treating "could not read the account" as a verdict would sign everybody out the moment the
     * database hiccuped.
     */
    private function readSignedInUser(): ?User
    {
        try {
            return $this->userService->getById($this->context->getUserData()->id ?? 0);
        } catch (Throwable $e) {
            logger($e->getMessage());

            return null;
        }
    }

    /**
     * Whether the master password was changed after this session got its copy.
     *
     * Such a session goes on encrypting with the old one, and nobody can open what it saves. The
     * time of the user's own copy does not tell: signing in from another browser renews it for both.
     *
     * Not in maintenance mode, where the change is made: whoever made it would be left out, unable
     * to sign in again to turn the mode off.
     */
    private function isMasterPasswordOutdated(): bool
    {
        $vault = $this->requireSessionContext()->getVault();

        if ($vault === null || $this->configData->isMaintenance()) {
            return false;
        }

        try {
            return $vault->getTimeSet() < (int)$this->configService->getByParam(
                MasterPass::PARAM_MASTER_PASS_TIME,
                '0'
            );
        } catch (Throwable $e) {
            logger($e->getMessage());

            return false;
        }
    }

    /**
     * Replace the session's copy of the user and their profile with the current ones.
     *
     * The profile is read afresh too, since an administrator editing it changes what every holder
     * may do. A profile that cannot be read keeps the one the session already has, for the same
     * reason as above.
     */
    private function refreshSignedInUser(User $user): void
    {
        $userDto = UserDto::fromModel($user);
        $previous = $this->context->getUserData();

        // Read on signing in only, and still right while the group is the same
        if ($userDto->userGroupId === $previous->userGroupId) {
            $userDto = $userDto->mutate(['userGroupName' => $previous->userGroupName]);
        }

        $this->context->setUserData($userDto);

        try {
            $this->context->setUserProfile(
                $this->userProfileService
                    ->getById($userDto->userProfileId ?? 0)
                    ->hydrate(ProfileData::class) ?? new ProfileData()
            );
        } catch (Throwable $e) {
            logger($e->getMessage());
        }
    }


    private function initUserSession(): void
    {
        $sessionContext = $this->requireSessionContext();

        $lastActivity = $sessionContext->getLastActivity();
        $inMaintenance = $this->configData->isMaintenance();

        // Session timeout
        if ($lastActivity > 0
            && !$inMaintenance
            && time() > $lastActivity + $this->getSessionLifeTime()
        ) {
            $sessionContext->restart();
        } else {
            $sidStartTime = $sessionContext->getSidStartTime();

            // Regenerate session's ID frequently to avoid fixation
            if ($sidStartTime === 0) {
                // Resolve this session's timeout and store it: getSessionLifeTime() writes it into
                // the session, and for a session this new nothing else has called it yet — the
                // check above short-circuits while there is no recorded activity. PHP's own
                // collector was told about the configured lifetime in initialize(), before the
                // session existed, which is the only moment PHP accepts it.
                $this->getSessionLifeTime();
            } elseif (!$inMaintenance
                      && SessionLifecycleHandler::needsRegenerate($sidStartTime)
                      && $this->context->isLoggedIn()
            ) {
                try {
                    $this->sessionKeyService?->reKey($sessionContext);
                } catch (CryptException $e) {
                    logger($e->getMessage());

                    $sessionContext->restart();

                    return;
                }
            }

            $sessionContext->setLastActivity(time());
        }
    }

    /**
     * Get the session timeout from the configuration.
     *
     * @return int the time in seconds
     */
    private function getSessionLifeTime(): int
    {
        $sessionContext = $this->requireSessionContext();
        $timeout = $sessionContext->getSessionTimeout();

        try {
            if ($this->isIndex || $timeout === null) {
                $userTimeout = $this->getSessionTimeoutForUser($timeout) ?: $this->configData->getSessionTimeout();

                logger('Session timeout: ' . $userTimeout);

                return $sessionContext->setSessionTimeout($userTimeout);
            }
        } catch (Exception $e) {
            processException($e);
        }

        return $timeout ?? $this->configData->getSessionTimeout();
    }

    /**
     * The web module always binds Context to a session-backed implementation
     * (see Infrastructure/Adapter/In/Web/module.php); this is only reachable
     * if that wiring is ever broken.
     */
    private function requireSessionContext(): SessionContext
    {
        if (!$this->context instanceof SessionContext) {
            throw new LogicException(sprintf('%s requires a session-backed context', self::class));
        }

        return $this->context;
    }

    /**
     * The session timeout an address-matched preset gives this user, if any.
     *
     * This reads `getClientAddress()`, which prefers the client-supplied Forwarded /
     * X-Forwarded-For header — deliberately, and unlike `Track::buildTrackRequest()` and
     * `InstallThrottle::check()`, which both key on REMOTE_ADDR precisely because that header is
     * spoofable. The difference is intended and should not be "fixed" to match them.
     *
     * The reason is that behind a reverse proxy REMOTE_ADDR is the proxy, so an address-based
     * preset would match every user or none, and the feature would stop working for exactly the
     * deployments that configure it. The two limiters accept that cost because rotating a header
     * defeats a brute-force limit outright; here it does not.
     *
     * What follows is that **this preset is not a security boundary**. Anyone can claim an address
     * and receive the timeout configured for it, so it decides convenience — a longer session on a
     * trusted network — and must not be relied on to shorten anyone's session against their will.
     * It extends an already-authenticated session; it grants no access.
     *
     * @throws ConstraintException
     * @throws InvalidArgumentException
     * @throws NoSuchPropertyException
     * @throws QueryException
     * @throws SPException
     */
    private function getSessionTimeoutForUser(?int $default = null): ?int
    {
        if ($this->context->isLoggedIn()) {
            $itemPreset = $this->itemPresetService->getForCurrentUser(ItemPresetInterface::ITEM_TYPE_SESSION_TIMEOUT);

            if ($itemPreset !== null && ($sessionTimeout = $itemPreset->hydrate(SessionTimeout::class)) !== null) {
                if (Address::check(
                    $this->request->getClientAddress(),
                    $sessionTimeout->getAddress(),
                    $sessionTimeout->getMask()
                )
                ) {
                    return $sessionTimeout->getTimeout();
                }
            }
        }

        return $default;
    }

    public function getName(): string
    {
        return 'web';
    }
}
