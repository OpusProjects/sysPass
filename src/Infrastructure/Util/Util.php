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

namespace SP\Infrastructure\Util;

use ReflectionType;
use ReflectionException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use SP\Infrastructure\File\FileHandler;
use ValueError;

/**
 * Class Util
 */
final class Util
{
    private const UNLIMITED_DOWNLOAD_CHUNK = 32 * 1024 ** 2;

    /**
     * Get PHP's maximum upload size.
     */
    public static function getMaxUpload(): int
    {
        return min(
            self::convertShortUnit(ini_get('upload_max_filesize')),
            self::convertShortUnit(ini_get('post_max_size')),
            self::convertShortUnit(ini_get('memory_limit'))
        );
    }

    public static function convertShortUnit(string $value): int
    {
        if (preg_match('/(\d+)([KMGkmg])/', $value, $match)) {
            return match (strtoupper($match[2])) {
                'K' => (int)$match[1] * 1024,
                'M' => (int)$match[1] * (1024 ** 2),
                'G' => (int)$match[1] * (1024 ** 3)
            };
        }

        return (int)$value;
    }

    /**
     * Adapter to convert a string of IDs into an array
     *
     * @return int[]
     */
    public static function itemsIdAdapter(string $itemsId, string $delimiter = ','): array
    {
        return array_map(
            static fn(string|int $value) => (int)$value,
            explode($delimiter, $itemsId)
        );
    }

    public static function getMaxDownloadChunk(): int
    {
        $memoryLimit = ini_get('memory_limit');

        // No limit. Any amount would do, and one kilobyte made a download crawl
        if ($memoryLimit < 0) {
            return self::UNLIMITED_DOWNLOAD_CHUNK;
        }

        return (int)(self::convertShortUnit(ini_get('memory_limit')) / FileHandler::CHUNK_FACTOR);
    }

    /**
     * @param string $class
     * @param string $method
     * @param array<int, int|float|string|null> $parametersValue
     * @return array<int, mixed>
     * @throws ReflectionException
     */
    public static function mapScalarParameters(string $class, string $method, array $parametersValue): array
    {
        $reflectionMethod = new ReflectionMethod($class, $method);

        $methodParameters = [];

        foreach ($reflectionMethod->getParameters() as $parameter) {
            $position = $parameter->getPosition();

            if (isset($parametersValue[$position])) {
                $types = self::getMethodParameterTypes($parameter);
                $type = $types ? $types[0]->getName() : 'string';

                $methodParameters[$position] = match ($type) {
                    'int' => (int)$parametersValue[$position],
                    'bool' => Util::boolval($parametersValue[$position]),
                    'float' => (float)$parametersValue[$position],
                    'array' => (array)$parametersValue[$position],
                    'object' => (object)$parametersValue[$position],
                    default => (string)$parametersValue[$position]
                };
            } elseif ($parameter->allowsNull()) {
                $methodParameters[$position] = null;
            } elseif (!$parameter->isOptional()) {
                throw new ValueError('Method parameter expects a value');
            }
        }

        return $methodParameters;
    }

    /**
     * @param ReflectionParameter $reflectionParameter
     * @return array<ReflectionNamedType>
     */
    public static function getMethodParameterTypes(ReflectionParameter $reflectionParameter): array
    {
        $reflectionType = $reflectionParameter->getType();

        if (!$reflectionType) {
            return [];
        }

        // An intersection has no single name to convert a request's value to
        return array_values(
            array_filter(
                $reflectionType instanceof ReflectionUnionType ? $reflectionType->getTypes() : [$reflectionType],
                static fn(ReflectionType $type) => $type instanceof ReflectionNamedType
            )
        );
    }

    /**
     * Checks a variable to see if it should be considered a boolean true or false.
     * Also takes into account some text-based representations of true of false,
     * such as 'false','N','yes','on','off', etc.
     *
     * @param mixed $in The variable to check
     * @param bool $strict If set to false, consider everything that is not false to
     *                      be true.
     *
     * @return bool The boolean equivalent or null (if strict, and no exact equivalent)
     * @author Samuel Levy <sam+nospam@samuellevy.com>
     *
     */
    public static function boolval(mixed $in, bool $strict = false): bool
    {
        $in = is_string($in) ? strtolower($in) : $in;

        // if not strict, we only have to check if something is false
        if (!$in
            || in_array($in, ['false', 'no', 'n', '0', 'off', false, 0], true)
        ) {
            return false;
        }

        if ($strict
            && in_array($in, ['true', 'yes', 'y', '1', 'on', true, 1], true)
        ) {
            return true;
        }

        // not strict? let the regular php bool check figure it out (will
        // largely default to true)
        return (bool)$in;
    }
}
