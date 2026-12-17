<?php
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

declare(strict_types=1);

namespace SP\Tests\Support;

use SP\Domain\Common\Adapters\Serde;

/**
 * Serializes an object the way sysPass 3 stored it, under the name of a class this version lacks.
 */
final class LegacyData
{
    /**
     * @param string[] $public The properties that were public; the rest are written as private
     */
    public static function serialize(object $object, string $class, array $public = []): string
    {
        $properties = Serde::deserializeProperties(serialize($object));
        unset($properties['crypt']);

        return self::build($class, $properties, $public);
    }

    /**
     * @param array<string, mixed> $properties
     * @param string[] $public
     */
    public static function build(string $class, array $properties, array $public = []): string
    {
        $body = '';

        foreach ($properties as $name => $value) {
            $key = in_array($name, $public, true) ? $name : "\0" . $class . "\0" . $name;
            $body .= serialize($key) . serialize($value);
        }

        return sprintf('O:%d:"%s":%d:{%s}', strlen($class), $class, count($properties), $body);
    }
}
