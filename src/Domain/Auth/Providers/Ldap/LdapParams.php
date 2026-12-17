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

namespace SP\Domain\Auth\Providers\Ldap;

use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Exceptions\ValidationException;
use SP\Domain\Http\Ports\RequestService;

use function SP\__u;

/**
 * Class LdapParams
 */
final class LdapParams
{
    /**
     * Anchored, and with the scheme kept out of the host.
     *
     * Unanchored, this matched a *prefix* of anything: `http://evil.com` produced the host `http`
     * and no error, because `[\w.-]+` happily matched the scheme's own letters. And with the
     * scheme inside the host group, `ldaps://host:1636` reached Laminas as the connect string
     * `ldaps://host` — Laminas uses a scheme-bearing host verbatim and appends no port, so the
     * 1636 the administrator configured was silently dropped in favour of 636.
     */
    private const REGEX_SERVER    = '^(?:(?<proto>ldaps?):\/\/)?(?<server>[\w\.\-]+)(?::(?<port>\d+))?$';
    private const REQUIRED_PARAMS = ['server', 'type', 'bindUser', 'bindPass'];

    private int     $port                  = 389;
    private ?string $searchBase            = null;
    private ?string $group                 = null;
    private bool    $tlsEnabled            = false;
    private bool    $sslEnabled            = false;
    private ?string $filterUserObject      = null;
    private ?string $filterGroupObject     = null;
    /** @var string[]|null */
    private ?array  $filterUserAttributes  = null;
    /** @var string[]|null */
    private ?array  $filterGroupAttributes = null;

    public function __construct(
        private readonly string       $server,
        private readonly LdapTypeEnum $type,
        private readonly string       $bindDn,
        private readonly string       $bindPass
    ) {
    }

    /**
     * @throws ValidationException
     */
    public static function fromConfig(ConfigDataInterface $configData): LdapParams
    {
        return self::fromArray(
            [
                'server' => $configData->getLdapServer(),
                'type' => $configData->getLdapType(),
                'bindUser' => $configData->getLdapBindUser(),
                'bindPass' => $configData->getLdapBindPass(),
                'searchBase' => $configData->getLdapBase(),
                'group' => $configData->getLdapGroup(),
                'tlsEnabled' => $configData->isLdapTlsEnabled(),
                'filterUserObject' => $configData->getLdapFilterUserObject(),
                'filterGroupObject' => $configData->getLdapFilterGroupObject(),
                'filterUserAttributes' => $configData->getLdapFilterUserAttributes(),
                'filterGroupAttributes' => $configData->getLdapFilterGroupAttributes(),
            ]
        );
    }

    /**
     * @param array<string, mixed> $params
     * @throws ValidationException
     */
    public static function fromArray(array $params): LdapParams
    {
        $validParams = count(
            array_filter(
                array_intersect_key($params, array_flip(self::REQUIRED_PARAMS)),
                static fn($v) => !empty($v)
            )
        );

        if ($validParams !== count(self::REQUIRED_PARAMS)) {
            throw ValidationException::error(__u('Missing LDAP parameters'));
        }

        $data = preg_match(sprintf("#%s#i", self::REGEX_SERVER), $params['server'], $serverAndPort);

        if ($data !== 1 || empty($serverAndPort)) {
            throw ValidationException::error(__u('Wrong LDAP parameters'));
        }

        $ldapParams = new self(
            $serverAndPort['server'],
            LdapTypeEnum::tryFrom($params['type']) ?: LdapTypeEnum::STD,
            $params['bindUser'],
            $params['bindPass']
        );

        $ldapParams->searchBase = $params['searchBase'];

        // The scheme selects the transport and the default port; an explicit port still wins.
        // The pattern is case-insensitive, so the captured scheme can be in any case. `proto` is
        // not the last group, so PHP always sets it — to '' when the scheme was not given — while
        // `port` is last and is simply absent, which is why only that one is guarded.
        $ldapParams->sslEnabled = strtolower($serverAndPort['proto']) === 'ldaps';
        $ldapParams->port = empty($serverAndPort['port'])
            ? ($ldapParams->sslEnabled ? 636 : 389)
            : (int)$serverAndPort['port'];
        $ldapParams->group = $params['group'];
        $ldapParams->tlsEnabled = $params['tlsEnabled'];
        $ldapParams->filterUserObject = $params['filterUserObject'];
        $ldapParams->filterGroupObject = $params['filterGroupObject'];
        $ldapParams->filterUserAttributes = $params['filterUserAttributes'];
        $ldapParams->filterGroupAttributes = $params['filterGroupAttributes'];

        return $ldapParams;
    }

    /**
     * @param RequestService $request
     * @return LdapParams
     * @throws ValidationException
     */
    public static function fromRequest(RequestService $request, ?ConfigDataInterface $stored = null): LdapParams
    {
        $server = $request->analyzeString('ldap_server');
        $bindUser = $request->analyzeString('ldap_binduser');
        $bindPass = $request->analyzeEncrypted('ldap_bindpass');

        // The form shows a mask instead of the stored password. It stands for that password only
        // with the server and the user it was saved for, or it would be sent to whatever server
        // the form names.
        if ($bindPass === '***'
            && $stored !== null
            && $server === $stored->getLdapServer()
            && $bindUser === $stored->getLdapBindUser()
        ) {
            $bindPass = $stored->getLdapBindPass();
        }

        return self::fromArray(
            [
                'server' => $server,
                'type' => $request->analyzeInt('ldap_server_type'),
                'bindUser' => $bindUser,
                'bindPass' => $bindPass,
                'searchBase' => $request->analyzeString('ldap_base'),
                'group' => $request->analyzeString('ldap_group'),
                'tlsEnabled' => $request->analyzeBool('ldap_tls_enabled', false),
                'filterUserObject' => $request->analyzeString('ldap_filter_user_object'),
                'filterGroupObject' => $request->analyzeString('ldap_filter_group_object'),
                'filterUserAttributes' => $request->analyzeArray('ldap_filter_user_attributes'),
                'filterGroupAttributes' => $request->analyzeArray('ldap_filter_group_attributes'),
            ]
        );
    }

    public function getFilterUserObject(): ?string
    {
        return $this->filterUserObject;
    }

    public function setFilterUserObject(?string $filterUserObject = null): void
    {
        if (!empty($filterUserObject)) {
            $this->filterUserObject = $filterUserObject;
        }
    }

    public function getFilterGroupObject(): ?string
    {
        return $this->filterGroupObject;
    }

    public function setFilterGroupObject(?string $filterGroupObject = null): void
    {
        if (!empty($filterGroupObject)) {
            $this->filterGroupObject = $filterGroupObject;
        }
    }

    /**
     * @return string[]|null
     */
    public function getFilterUserAttributes(): ?array
    {
        return $this->filterUserAttributes;
    }

    /**
     * @param string[]|null $filterUserAttributes
     */
    public function setFilterUserAttributes(?array $filterUserAttributes = null): void
    {
        $this->filterUserAttributes = $filterUserAttributes;
    }

    /**
     * @return string[]|null
     */
    public function getFilterGroupAttributes(): ?array
    {
        return $this->filterGroupAttributes;
    }

    /**
     * @param string[]|null $filterGroupAttributes
     */
    public function setFilterGroupAttributes(?array $filterGroupAttributes = null): void
    {
        $this->filterGroupAttributes = $filterGroupAttributes;
    }

    public function getPort(): int
    {
        return $this->port;
    }

    public function setPort(int $port): LdapParams
    {
        $this->port = $port;

        return $this;
    }

    public function getSearchBase(): ?string
    {
        return $this->searchBase;
    }

    public function setSearchBase(string $searchBase): LdapParams
    {
        $this->searchBase = $searchBase;

        return $this;
    }

    public function getBindDn(): ?string
    {
        return $this->bindDn;
    }

    public function getBindPass(): ?string
    {
        return $this->bindPass;
    }

    public function getGroup(): ?string
    {
        return $this->group;
    }

    public function setGroup(string $group): LdapParams
    {
        $this->group = $group;

        return $this;
    }

    public function getServer(): ?string
    {
        return $this->server;
    }

    public function getType(): LdapTypeEnum
    {
        return $this->type;
    }

    /**
     * Whether the server was given as `ldaps://`, which is LDAP over TLS on its own port — distinct
     * from `tlsEnabled`, which is StartTLS negotiated on the plain port.
     */
    public function isSslEnabled(): bool
    {
        return $this->sslEnabled;
    }

    public function isTlsEnabled(): bool
    {
        return $this->tlsEnabled;
    }

    public function setTlsEnabled(bool $tlsEnabled): LdapParams
    {
        $this->tlsEnabled = $tlsEnabled;

        return $this;
    }
}
