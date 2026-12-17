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

namespace SP\Infrastructure\Context;

use SP\Domain\Core\Exceptions\ContextException;
use Exception;
use SessionHandlerInterface;
use SP\Domain\Account\Dtos\AccountCacheDto;
use SP\Domain\Account\Dtos\AccountSearchFilterDto;
use SP\Domain\Core\Context\SessionContext;
use SP\Domain\Core\Crypt\VaultInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;

use function SP\getLastCaller;
use function SP\logger;
use function SP\processException;

/**
 * Class Session
 */
class Session extends ContextBase implements SessionContext
{
    public function __construct(?SessionHandlerInterface $sessionHandler = null)
    {
        parent::__construct();

        if ($sessionHandler) {
            session_set_save_handler($sessionHandler);
        }
    }

    /**
     * Closes session
     */
    public static function close(): void
    {
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_commit();

            logger(sprintf('Session close: caller=%s', getLastCaller()));
        }
    }

    /**
     * Returns the visual theme used in sysPass
     */
    public function getTheme(): string
    {
        // Defaulted, because a session that has not been given a theme yet would otherwise return
        // null from a method declared to return a string, and raise on the way out.
        return $this->getContextKey('theme', '');
    }

    /**
     * Return a context variable's value
     */
    protected function getContextKey(string $key, mixed $default = null): mixed
    {
        try {
            return parent::getContextKey($key, $default);
        } catch (ContextException $e) {
            processException($e);
        }

        return $default;
    }

    /**
     * Sets the visual theme used in sysPass
     */
    public function setTheme(string $theme): void
    {
        $this->setContextKey('theme', $theme);
    }


    /**
     * Set a context variable and its value
     *
     * @template T
     * @param T $value
     * @return T
     */
    protected function setContextKey(string $key, mixed $value): mixed
    {
        try {
            if (PHP_SESSION_ACTIVE !== session_status()) {
                logger('Session locked; key=' . $key);
            }

            return parent::setContextKey($key, $value);
        } catch (ContextException $e) {
            processException($e);
        }

        return null;
    }

    /**
     * Sets the configuration load time
     */
    public function setConfigTime(int $time): void
    {
        $this->setContextKey('configTime', $time);
    }

    /**
     * Returns the configuration load time
     */
    public function getConfigTime(): int
    {
        return (int)$this->getContextKey('configTime');
    }

    /**
     * Sets the user data in the session.
     */
    public function setUserData(?UserDto $userDto = null): void
    {
        $this->persistContextKey('user', $userDto);
    }

    /**
     * Gets the user profile object from the session.
     */
    public function getUserProfile(): ?ProfileData
    {
        return $this->getContextKey('userProfile');
    }

    /**
     * Sets the user profile object in the session.
     */
    public function setUserProfile(ProfileData $profileData): void
    {
        $this->setContextKey('userProfile', $profileData);
    }

    public function getSearchFilters(): ?AccountSearchFilterDto
    {
        return $this->getContextKey('searchFilters');
    }

    public function setSearchFilters(?AccountSearchFilterDto $searchFilters): void
    {
        $this->persistContextKey('searchFilters', $searchFilters);
    }

    public function resetAccountAcl(): void
    {
        $this->setContextKey('accountAcl', null);
    }

    /**
     * Returns whether the user is logged in
     */
    public function isLoggedIn(): bool
    {
        return (bool) $this->getUserData()->login;
    }

    /**
     * Returns the user data in the session.
     */
    public function getUserData(): UserDto
    {
        return $this->getContextKey('user', new UserDto());
    }

    /**
     * Sets whether the user is fully authorized
     */
    public function setAuthCompleted(bool $bool): void
    {
        $this->setContextKey('authCompleted', $bool);
    }

    /**
     * Returns whether the user is fully logged in
     */
    public function getAuthCompleted(): bool
    {
        return (bool)$this->getContextKey('authCompleted', false);
    }

    /**
     * Takes the temporary master password, and forgets it
     *
     * It is put here by the administrator who generated it, so that the page rendered after the
     * generating request can show it once — there is nowhere else to keep it for that one hop, and
     * it is deliberately not persisted anywhere in plaintext.
     *
     * Reading it clears it. It used to stay for the life of that administrator's session, and the
     * Configuration page reads it on every load, so a value meant to be shown once was rendered
     * into the HTML again on every later visit — after it had expired, after its recipients had
     * used it, and after the master password had been rotated. Nothing anywhere removed it: there
     * was no clear for it to call.
     */
    public function takeTemporaryMasterPass(): ?string
    {
        $tempMasterPass = $this->getContextKey('tempmasterpass');

        if ($tempMasterPass !== null) {
            $this->persistContextKey('tempmasterpass', null);
        }

        return $tempMasterPass;
    }

    /**
     * Sets a temporary master password
     */
    public function setTemporaryMasterPass(string $password): void
    {
        $this->persistContextKey('tempmasterpass', $password);
    }

    /**
     * Returns the public key
     */
    public function getPublicKey(): ?string
    {
        return $this->getContextKey('pubkey');
    }

    /**
     * Sets the public key
     */
    public function setPublicKey(string $key): void
    {
        $this->setContextKey('pubkey', $key);
    }

    /**
     * Returns the session timeout
     */
    public function getSessionTimeout(): ?int
    {
        return $this->getContextKey('sessionTimeout');
    }

    /**
     * Sets the session timeout
     */
    public function setSessionTimeout(int $timeout): int
    {
        $this->setContextKey('sessionTimeout', $timeout);

        return $timeout;
    }

    /**
     * Returns the time of the last activity
     */
    public function getLastActivity(): int
    {
        return $this->getContextKey('lastActivity', 0);
    }

    /**
     * Sets the time of the last activity
     */
    public function setLastActivity(int $time): void
    {
        $this->setContextKey('lastActivity', $time);
    }

    /**
     * Returns the activity start time.
     */
    public function getStartActivity(): int
    {
        return $this->getContextKey('startActivity', 0);
    }

    /**
     * Sets the session language
     */
    public function setLocale(string $locale): void
    {
        $this->persistContextKey('locale', $locale);
    }

    /**
     * Returns the session language
     */
    public function getLocale(): ?string
    {
        return $this->getContextKey('locale');
    }

    /**
     * Returns the colors associated with the accounts, keyed by the id they belong to.
     *
     * An array, because that is what setAccountColor() stores: declared as a string, this raised
     * on its way out the first time anybody read it back.
     *
     * @return array<int, string>
     */
    public function getAccountColor(): array
    {
        return $this->getContextKey('accountcolor', []);
    }

    /**
     * Sets the color associated with an account
     */
    public function setAccountColor(array $color): void
    {
        $this->setContextKey('accountcolor', $color);
    }

    /**
     * Returns the application status
     */
    public function getAppStatus(): ?string
    {
        return $this->getContextKey('status');
    }

    /**
     * Sets the application status
     */
    public function setAppStatus(string $status): void
    {
        $this->setContextKey('status', $status);
    }

    /**
     * Return the CSRF key
     */
    public function getCSRF(): ?string
    {
        return $this->getContextKey('csrf');
    }

    /**
     * Set the CSRF key
     */
    public function setCSRF(string $csrf): void
    {
        $this->setContextKey('csrf', $csrf);
    }

    /**
     * Resets the application status
     */
    public function resetAppStatus(): ?bool
    {
        return $this->setContextKey('status', null);
    }

    /**
     * Returns the encrypted master key
     */
    public function getVault(): ?VaultInterface
    {
        return $this->getContextKey('vault');
    }

    /**
     * Sets the encrypted master key
     */
    public function setVault(VaultInterface $vault): void
    {
        $this->persistContextKey('vault', $vault);
    }

    /**
     * Sets the accounts cache
     */
    public function setAccountsCache(array $accountsCache): void
    {
        $this->setContextKey('accountsCache', $accountsCache);
    }

    /**
     * Returns the accounts cache
     *
     * @return AccountCacheDto[]|null
     */
    public function getAccountsCache(): ?array
    {
        return $this->getContextKey('accountsCache');
    }

    /**
     * End the session and start another one, with nothing in it
     *
     * Restarting PHP's alone left this object with everything the old one held, so the request that
     * found the session expired was still served to whoever had been signed in.
     *
     * @throws ContextException
     */
    public function restart(): void
    {
        try {
            SessionLifecycleHandler::restart();
        } catch (Exception $e) {
            throw ContextException::from($e);
        }

        $this->releaseContext();
        $this->start();
    }

    /**
     * @throws ContextException
     * @throws SPException
     */
    public function initialize(): void
    {
        try {
            SessionLifecycleHandler::start();
        } catch (Exception $e) {
            throw ContextException::from($e);
        }

        $this->start();
    }

    /**
     * Set a context variable that the next requests have to find
     *
     * The session is closed before the controllers run, so that a slow request does not hold the
     * others. What they set afterwards was left in this request and lost with it: the language, the
     * search, the new master password, the temporary one that is shown once. It is opened again only
     * to write the value.
     *
     * Not when it is another session by now, because it was ended or given another id meanwhile:
     * writing the user there would sign them in again.
     *
     * @template T
     * @param T $value
     * @return T
     */
    private function persistContextKey(string $key, mixed $value): mixed
    {
        if (PHP_SESSION_ACTIVE === session_status()
            || session_id() === ''
            || headers_sent()
            || !$this->isInitialized()
        ) {
            return $this->setContextKey($key, $value);
        }

        $this->setContextKey($key, $value);

        try {
            SessionLifecycleHandler::start();

            $stored = $_SESSION['context'] ?? null;

            if ($stored instanceof ContextCollection
                && $stored->get('sidStartTime') === $this->getSidStartTime()
            ) {
                $stored->set($key, $value);
            }
        } catch (Exception $e) {
            processException($e);
        } finally {
            self::close();
        }

        return $value;
    }

    /**
     * Keep the data in the session that PHP has open
     *
     * @throws ContextException
     */
    private function start(): void
    {
        $this->setContextReference($_SESSION);

        if ($this->getSidStartTime() === 0) {
            $this->setSidStartTime(time());
            $this->setStartActivity(time());
        }
    }

    /**
     * Returns the time when the session SID was created
     */
    public function getSidStartTime(): int
    {
        return $this->getContextKey('sidStartTime', 0);
    }

    /**
     * Sets the SID creation time
     */
    public function setSidStartTime(int $time): int
    {
        $this->setContextKey('sidStartTime', $time);

        return $time;
    }

    /**
     * Sets the activity start time
     */
    public function setStartActivity(int $time): int
    {
        $this->setContextKey('startActivity', $time);

        return $time;
    }

    public function setPluginKey(string $pluginName, string $key, mixed $value): mixed
    {
        /** @var ContextCollection $ctxKey */
        $ctxKey = $this->getContextKey($pluginName, new ContextCollection());
        $ctxKey->set($key, $value);

        $this->setContextKey($pluginName, $ctxKey);

        return $value;
    }

    public function getPluginKey(string $pluginName, string $key): mixed
    {
        /** @var ContextCollection|null $ctxKey null when no key was ever set for this plugin */
        $ctxKey = $this->getContextKey($pluginName);

        return $ctxKey?->get($key);
    }
}
