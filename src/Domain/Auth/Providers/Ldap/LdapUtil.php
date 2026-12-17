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

/** @noinspection PhpComposerExtensionStubsInspection */

namespace SP\Domain\Auth\Providers\Ldap;

/**
 * Class LdapUtil
 *
 * @package SP\Auth\Ldap
 */
final class LdapUtil
{
    /**
     * Get the group name from the CN
     *
     * @param string $group
     *
     * @return string|null
     */
    public static function getGroupName(string $group): ?string
    {
        // A comma that belongs to the name comes escaped, as "\," or by its code
        if (preg_match('/^cn=(?<groupname>(?:\\\\.|[^,\\\\])+),.*/i', $group, $matches)) {
            return preg_replace_callback(
                '/\\\\([0-9a-f]{2}|.)/i',
                static fn(array $escaped) => strlen($escaped[1]) === 2 ? (string)hex2bin($escaped[1]) : $escaped[1],
                $matches['groupname']
            );
        }

        return null;
    }

    /**
     * @param string[] $attributes
     * @param string $value
     *
     * @return string
     */
    public static function getAttributesForFilter(array $attributes, string $value): string
    {
        $value = ldap_escape($value, '', LDAP_ESCAPE_FILTER);

        return implode(
            '',
            array_map(
                static fn($attribute) => sprintf('(%s=%s)', $attribute, $value),
                $attributes
            )
        );
    }
}
