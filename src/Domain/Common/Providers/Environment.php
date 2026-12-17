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

namespace SP\Domain\Common\Providers;

/**
 * Class Environment
 */
final class Environment
{
    private const MIN_PHP_VERSION = 80400;
    private const MAX_PHP_VERSION = 80600;

    /**
     * Check whether sysPass is running on Windows.
     */
    public static function checkIsWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    /**
     * Check the PHP version.
     *
     * @param int $versionId The version to check, the running one by default
     */
    public static function checkPhpVersion(int $versionId = PHP_VERSION_ID): bool
    {
        return $versionId >= self::MIN_PHP_VERSION && $versionId < self::MAX_PHP_VERSION;
    }
}
