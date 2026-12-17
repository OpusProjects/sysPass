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

namespace SP\Infrastructure\Database;

use Aura\SqlQuery\Common\Select;
use Aura\SqlQuery\QueryInterface;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Database\Ports\QueryDataInterface;

use function SP\__u;

/**
 * Class QueryData
 *
 * @template-covariant T of object
 * @implements QueryDataInterface<T>
 */
final class QueryData implements QueryDataInterface
{
    private ?string $onErrorMessage = null;

    /**
     * @param class-string<T> $mapClassName The class the rows are built as
     */
    public function __construct(private readonly QueryInterface $query, private readonly string $mapClassName)
    {
    }

    /**
     * Build from a query whose rows have no class of their own
     *
     * @return QueryData<Simple>
     */
    public static function build(QueryInterface $query): QueryData
    {
        return new self($query, Simple::class);
    }

    /**
     * @template U of object
     * @param class-string<U> $class
     * @return QueryData<U>
     */
    public static function buildWithMapper(QueryInterface $query, string $class): QueryData
    {
        return new self($query, $class);
    }

    public function getQuery(): QueryInterface
    {
        return $this->query;
    }

    /**
     * @return class-string<T>
     */
    public function getMapClassName(): string
    {
        return $this->mapClassName;
    }

    /**
     * Get this query with its rows built as the given class
     *
     * @template U of object
     * @param class-string<U> $class
     * @return QueryData<U>
     */
    public function setMapClassName(string $class): QueryData
    {
        $queryData = new self($this->query, $class);
        $queryData->onErrorMessage = $this->onErrorMessage;

        return $queryData;
    }

    /**
     * @throws QueryException
     */
    public function getQueryCount(): QueryInterface
    {
        if ($this->query instanceof Select) {
            $countQuery = (clone $this->query)
                ->resetCols()
                ->resetOrderBy()
                ->resetGroupBy()
                ->resetHaving()
                ->page(0);

            $countQuery->cols(['COUNT(*)']);

            return $countQuery;
        }

        throw new QueryException(__u('Invalid query type for count'));
    }

    public function getOnErrorMessage(): string
    {
        return $this->onErrorMessage ?: __u('Error while querying');
    }

    public function setOnErrorMessage(string $onErrorMessage): static
    {
        $this->onErrorMessage = $onErrorMessage;

        return $this;
    }
}
