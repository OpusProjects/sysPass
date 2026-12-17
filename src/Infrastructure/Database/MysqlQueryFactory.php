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

use Aura\SqlQuery\Mysql\Delete;
use Aura\SqlQuery\Mysql\Update;
use Aura\SqlQuery\QueryFactory;

/**
 * Builds the queries of the database sysPass runs on.
 *
 * The library's own factory answers with what every database has in common, where an update or a
 * delete has no limit. The repositories set one, and here it is part of what they get.
 */
final class MysqlQueryFactory extends QueryFactory
{
    public function __construct()
    {
        parent::__construct('mysql');
    }

    /**
     * Returns a new UPDATE query, which can be ordered and limited
     */
    public function newUpdate(): Update
    {
        return new Update($this->getQuoter(), $this->newBuilder('Update'));
    }

    /**
     * Returns a new DELETE query, which can be ordered and limited
     */
    public function newDelete(): Delete
    {
        return new Delete($this->getQuoter(), $this->newBuilder('Delete'));
    }
}
