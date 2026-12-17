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

namespace SP\Domain\Common\Dtos;

use Closure;
use JsonSerializable;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Common\Enums\ResponseStatus;
use SP\Domain\Core\Exceptions\SPException;
use stdClass;

use function SP\__;

/**
 * Class ActionResponse
 */
final readonly class ActionResponse implements JsonSerializable
{

    /**
     * @param string[]|string|Closure $subject
     * @param mixed[]|string|stdClass|null $extra
     */
    public function __construct(
        public ResponseStatus             $status,
        public array|string|Closure $subject,
        public array|string|stdClass|null $extra = null
    ) {
    }

    /**
     * @param string[]|string|stdClass $subject
     * @param mixed[]|string|null $extra
     */
    public static function ok(array|string|stdClass $subject, array|string|null $extra = null): ActionResponse
    {
        return new self(ResponseStatus::OK, $subject, $extra);
    }

    /**
     * @param string[]|string|stdClass $subject
     * @param mixed[]|string|null $extra
     */
    public static function error(array|string|stdClass $subject, array|string|null $extra = null): ActionResponse
    {
        return new self(ResponseStatus::ERROR, $subject, $extra);
    }

    /**
     * @param string[]|string|stdClass $subject
     * @param mixed[]|string|null $extra
     */
    public static function warning(array|string|stdClass $subject, array|string|null $extra = null): ActionResponse
    {
        return new self(ResponseStatus::WARNING, $subject, $extra);
    }

    /**
     * @throws SPException
     */
    public static function toJson(ActionResponse $actionResponse): string
    {
        return Serde::serializeJson($actionResponse);
    }

    public static function toPlain(ActionResponse $actionResponse): string
    {
        return match (gettype($actionResponse->subject)) {
            'string' => $actionResponse->subject,
            'array' => implode(PHP_EOL, $actionResponse->subject),
            default => '',
        };
    }

    /**
     * Specify data which should be serialized to JSON
     *
     * @link  http://php.net/manual/en/jsonserializable.jsonserialize.php
     * @return array{status: string, description: string|string[], data: mixed[]|string|stdClass|null}
     * data which can be serialized by <b>json_encode</b>,
     * which is a value of any type other than a resource.
     * @since 5.4.0
     */
    public function jsonSerialize(): array
    {
        return [
            'status' => $this->status->name,
            'description' => $this->adaptSubject(),
            'data' => $this->adaptExtra(),
        ];
    }

    /**
     * @return string|string[]
     */
    private function adaptSubject(): string|array
    {
        return match (gettype($this->subject)) {
            'string' => __($this->subject),
            'array' => array_map(__(...), $this->subject),
            default => '',
        };
    }

    /**
     * Translate the extra lines of a message, which the browser shows below it
     *
     * Anything that is not plain text, or a list of it, is data and goes as it is.
     *
     * @return mixed[]|string|stdClass|null
     */
    private function adaptExtra(): array|string|stdClass|null
    {
        // Gettext answers an empty text with the header of its catalogue.
        $translate = static fn(string $text): string => $text === '' ? '' : __($text);

        if (is_string($this->extra)) {
            return $translate($this->extra);
        }

        return is_array($this->extra)
               && array_is_list($this->extra)
               && array_filter($this->extra, is_string(...)) === $this->extra
            ? array_map($translate, $this->extra)
            : $this->extra;
    }
}
