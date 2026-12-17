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

namespace SP\Domain\Auth\Providers;

use SP\Domain\Auth\Providers\Browser\BrowserAuthData;
use SP\Domain\Auth\Providers\Database\DatabaseAuthData;
use SP\Domain\Auth\Providers\Ldap\LdapAuthData;
use SP\Application\Application;
use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Domain\Auth\Services\AuthException;
use SP\Domain\Common\Providers\Provider;
use SP\Domain\User\Dtos\UserDto;
use SplObjectStorage;

use function SP\__u;

defined('APP_ROOT') || die();

/**
 * Class AuthProvider
 *
 * This class is responsible for performing sysPass user authentication.
 */
final class AuthProvider extends Provider implements AuthProviderService
{
    /**
     * @var SplObjectStorage<AuthService<LdapAuthData|DatabaseAuthData|BrowserAuthData>, AuthType>
     */
    protected readonly SplObjectStorage $auths;

    public function __construct(Application $application)
    {
        parent::__construct($application);

        $this->auths = new SplObjectStorage();
    }

    /**
     * Register authentication methods
     *
     * @param AuthService<LdapAuthData|DatabaseAuthData|BrowserAuthData> $auth
     * @param AuthType $authTypeEnum
     * @throws AuthException
     */
    public function registerAuth(AuthService $auth, AuthType $authTypeEnum): void
    {
        if ($this->auths->offsetExists($auth)) {
            throw AuthException::error(__u('Authentication already initialized'), $auth::class);
        }

        $this->auths->offsetSet($auth, $authTypeEnum);
    }

    /**
     * @inheritDoc
     */
    public function doAuth(UserLoginDto $userLoginData, callable $callback): ?UserDto
    {
        $this->auths->rewind();

        while ($this->auths->valid()) {
            $authResult = new AuthResult(
                $this->auths->getInfo(),
                $this->auths->current()->authenticate($userLoginData)
            );

            $callback($authResult);

            $authData = $authResult->getAuthData();

            // A directory or the web server can vouch for the user, but only the database knows who
            // that is here. Stopping at the first one that says yes returned nobody, and the login
            // ended in an internal error; the callback has created or updated the user by now, so
            // the provider that does know them comes next.
            if ($authData->isAuthoritative() && $authData->isOk() && $authData->getUserDataDto() !== null) {
                return $authData->getUserDataDto();
            }

            $this->auths->next();
        }

        return null;
    }
}
