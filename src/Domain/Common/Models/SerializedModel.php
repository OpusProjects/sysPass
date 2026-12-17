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

namespace SP\Domain\Common\Models;

use ReflectionClass;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Common\Attributes\Hydratable;

/**
 * Trait SerializedModel
 */
trait SerializedModel
{
    /**
     * @template THydrate of object
     * @param class-string<THydrate> $class
     * @return THydrate|null
     */
    public function hydrate(string $class): ?object
    {
        return $this->parseAttribute(
            function (Hydratable $hydratable) use ($class) {
                $valid = array_filter(
                    $hydratable->getTargetClass(),
                    static fn(string $targetClass) => is_a($class, $targetClass, true)
                );

                $property = $this->{$hydratable->getSourceProperty()};

                if (!empty($valid) && $property !== null) {
                    return self::deserializeWithFallback($property, $class);
                }

                return null;
            }
        );
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private static function deserializeWithFallback(string $data, string $class): object
    {
        if (str_starts_with($data, '{') || str_starts_with($data, '[')) {
            return Serde::deserializeObjectFromJson($data, $class);
        }

        return Serde::deserialize($data, $class);
    }

    private function parseAttribute(callable $callback): mixed
    {
        // A class does not inherit the attributes of its parent, and the models that add the columns
        // of a join are children of the one that has it.
        for ($class = new ReflectionClass($this); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getAttributes(Hydratable::class) as $attribute) {
                return $callback($attribute->newInstance());
            }
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function dehydrate(object $object): static|null
    {
        return $this->parseAttribute(
            function (Hydratable $hydratable) use ($object) {
                $valid = array_filter(
                    $hydratable->getTargetClass(),
                    static fn(string $targetClass) => is_a($object, $targetClass)
                );

                if (!empty($valid)) {
                    return $this->mutate([$hydratable->getSourceProperty() => Serde::serializeObjectToJson($object)]);
                }

                return $this;
            }
        );
    }
}
