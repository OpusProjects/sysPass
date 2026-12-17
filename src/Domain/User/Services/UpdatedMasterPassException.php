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

namespace SP\Domain\User\Services;

use SP\Domain\Core\Exceptions\SPException;
use Throwable;

use function SP\__u;

/**
 * Class UpdatedMasterPassException
 */
final class UpdatedMasterPassException extends SPException
{
    /**
     * The text is always the same one unless another is given
     */
    public function __construct(
        ?string    $message = null,
        int        $type = SPException::ERROR,
        ?string    $hint = null,
        int|string $code = 0,
        ?Throwable $previous = null
    ) {
        parent::__construct(
            $message ?? __u('Master password updated'),
            $type,
            $hint ?? __u('Please, restart the session for update it'),
            $code,
            $previous
        );
    }
}
