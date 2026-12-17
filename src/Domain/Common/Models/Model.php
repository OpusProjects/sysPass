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

use ArrayAccess;
use Error;
use JsonSerializable;
use SP\Domain\Common\Adapters\PrintableTrait;

/**
 * Class Model
 *
 * @implements ArrayAccess<string, mixed>
 *
 * Its copies are built with the constructor, so every model takes the same parameters
 *
 * @phpstan-consistent-constructor
 */
abstract class Model implements JsonSerializable, ArrayAccess
{
    use PrintableTrait;

    /**
     * Dynamically declared properties. Must not be class' properties
     *
     * @var array<string, mixed>
     */
    private array $properties = [];

    /**
     * @param array<string, mixed>|null $properties
     */
    public function __construct(?array $properties = [])
    {
        $this->assignProperties($properties);
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function assignProperties(array $properties): void
    {
        $selfProperties = array_intersect_key($properties, $this->getClassProperties());

        foreach ($selfProperties as $property => $value) {
            $this->{$property} = $value;
        }

        $this->properties = array_diff_key($properties, $selfProperties);
    }

    /**
     * @return array<string, mixed>
     */
    private function getClassProperties(): array
    {
        return array_filter(
            get_object_vars($this),
            static fn(string $key) => $key !== 'properties' && $key !== 'fields',
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Build a new concrete object from a simple model
     *
     * @param Model|Simple $model
     *
     * @return static
     */
    final public static function buildFromSimpleModel(Model|Simple $model): static
    {
        return new static($model->toArray(null, null, true));
    }

    /**
     * @param string[]|null $only Include only these properties
     * @param string[]|null $exclude Filter out these properties
     * @param bool $includeOuter Whether to include non-class properties
     *
     * @return array<string, mixed>
     */
    final public function toArray(?array $only = null, ?array $exclude = null, bool $includeOuter = false): array
    {
        $fields = $this->getClassProperties();

        if ($includeOuter) {
            $fields = array_merge($fields, $this->properties);
        }

        if (null !== $only) {
            $fields = array_intersect_key($fields, array_flip($only));
        }

        if (null !== $exclude) {
            $fields = array_diff_key($fields, array_flip($exclude));
        }

        return $fields;
    }

    /**
     * @param string[]|null $exclude
     *
     * @return string[]
     */
    final public static function getColsWithPreffix(string $preffix, ?array $exclude = null): array
    {
        return array_map(static fn(string $name) => sprintf('%s.%s', $preffix, $name), self::getCols($exclude));
    }

    /**
     * Get columns name for this model
     *
     * @param string[]|null $exclude The columns to filter out from this model
     *
     * @return string[]
     */
    final public static function getCols(?array $exclude = null): array
    {
        return array_keys((new static())->toArray(null, $exclude));
    }

    /**
     * Assign an outer (non-class) property.
     *
     * Only for models that deliberately accept dynamic assignment — currently just Simple, which
     * PDO::FETCH_CLASS populates through __set(). It has to land in the same bag toArray() reads,
     * or the values are invisible to toArray()/mutate()/Dto::fromModel(). Model::__set() itself
     * still throws: models stay immutable.
     */
    protected function setOuterProperty(string $name, mixed $value): void
    {
        $this->properties[$name] = $value;
    }

    public function offsetExists(mixed $offset): bool
    {
        return array_key_exists($offset, $this->properties);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->properties[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new Error('Cannot modify internal property');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new Error('Cannot unset internal property');
    }

    /**
     * Create a new object with properties changed
     *
     * @param array<string, mixed> $properties
     *
     * @return static
     */
    final public function mutate(array $properties): static
    {
        // includeOuter, or a model whose values live in the outer bag (a joined column, or any
        // Simple) comes back holding nothing but $properties — changing one field silently
        // discarded every other one.
        return new static(array_merge($this->toArray(includeOuter: true), $properties));
    }

    /**
     * Specify data which should be serialized to JSON
     *
     * @link  http://php.net/manual/en/jsonserializable.jsonserialize.php
     * @return array<string, mixed> data which can be serialized by <b>json_encode</b>,
     *        which is a value of any type other than a resource.
     * @since 5.4.0
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * Get a property's value, either a declared (possibly protected) class property
     * or a dynamically assigned outer/non-class property
     *
     * @param string $name
     *
     * @return mixed
     */
    public function __get(string $name)
    {
        if (array_key_exists($name, $this->properties)) {
            return $this->properties[$name];
        }

        return $this->{$name} ?? null;
    }

    /**
     * Whether a property (class or outer) is set to a non-null value
     *
     * @param string $name
     *
     * @return bool
     */
    public function __isset(string $name): bool
    {
        return $this->__get($name) !== null;
    }

    /**
     * @param string $name
     * @param mixed $value
     * @return void
     */
    public function __set(string $name, mixed $value): void
    {
        throw new Error('Dynamic properties not allowed');
    }
}
