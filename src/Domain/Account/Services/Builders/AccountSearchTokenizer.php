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

namespace SP\Domain\Account\Services\Builders;

use SP\Domain\Account\Dtos\AccountSearchTokensDto;
use SP\Domain\Account\Ports\AccountSearchConstants;
use SP\Domain\Common\Providers\Filter;

/**
 * Class AccountSearchTokenizer
 */
final class AccountSearchTokenizer
{
    private const FILTER_KEY_SUBJECT   = 'subject';
    private const FILTER_KEY_CONDITION = 'condition';
    private const SEARCH_REGEX_FILTERS = /** @lang RegExp */
        '/\b(?<subject>\w+):(?<condition>"[^"]+"|\'[^\']+\'|[^\s"]+)/u';

    private const FILTERS = [
        'condition' => [
            'subject' => ['is', 'not'],
            'condition' => ['expired', 'private'],
        ],
        'items' => [
            'subject' => [
                'id' => AccountSearchConstants::FILTER_ACCOUNT_ID,
                'user' => AccountSearchConstants::FILTER_USER_NAME,
                'group' => AccountSearchConstants::FILTER_GROUP_NAME,
                'file' => AccountSearchConstants::FILTER_FILE_NAME,
                'owner' => AccountSearchConstants::FILTER_OWNER,
                'maingroup' => AccountSearchConstants::FILTER_MAIN_GROUP,
                'client' => AccountSearchConstants::FILTER_CLIENT_NAME,
                'category' => AccountSearchConstants::FILTER_CATEGORY_NAME,
                'name_regex' => AccountSearchConstants::FILTER_ACCOUNT_NAME_REGEX,
            ],
            'condition' => null,
        ],
        'operator' => [
            'subject' => ['op'],
            'condition' => [AccountSearchConstants::FILTER_CHAIN_AND, AccountSearchConstants::FILTER_CHAIN_OR],
        ],
    ];

    /**
     * @param string $search
     *
     * @return AccountSearchTokensDto|null
     */
    public function tokenizeFrom(string $search): ?AccountSearchTokensDto
    {
        $items = [];
        $conditions = [];
        $operator = null;

        // A `word:value` pair is taken out of the text only when it is a filter this class knows.
        // Anything else, like the host and port in "example.com:8080", is what the user is looking for.
        $searchWithoutFilters = preg_replace_callback(
            self::SEARCH_REGEX_FILTERS,
            static function (array $match) use (&$items, &$conditions, &$operator): string {
                $subject = $match[self::FILTER_KEY_SUBJECT];
                $value = self::unquote($match[self::FILTER_KEY_CONDITION]);

                if (isset(self::FILTERS['items'][self::FILTER_KEY_SUBJECT][$subject])) {
                    $items[self::FILTERS['items'][self::FILTER_KEY_SUBJECT][$subject]] = $value;

                    return '';
                }

                if (self::isKnown('condition', $subject, $value)) {
                    $conditions[] = sprintf('%s:%s', $subject, $value);

                    return '';
                }

                if (self::isKnown('operator', $subject, $value)) {
                    $operator = $value;

                    return '';
                }

                return $match[0];
            },
            $search
        ) ?? $search;

        // Not empty(): PHP reads the string "0" as empty, and searching for 0 is a search. With
        // nothing else in the query, returning null here dropped the term entirely and the caller
        // came back with the whole unfiltered list.
        if ($searchWithoutFilters === '' && $items === [] && $conditions === [] && $operator === null) {
            return null;
        }

        return new AccountSearchTokensDto(
            Filter::safeSearchString(trim($searchWithoutFilters)),
            array_values(array_unique($conditions)),
            $items,
            $operator,
        );
    }

    /**
     * Take off the quotes around a value, when it has the same one at both ends.
     */
    private static function unquote(string $value): string
    {
        return preg_replace('/^(["\'])(.*)\1$/su', '$2', $value) ?? $value;
    }

    /**
     * Whether a pair is one of the closed lists: the conditions (`is:private`) or the operator.
     */
    private static function isKnown(string $type, string $subject, string $value): bool
    {
        return in_array($subject, self::FILTERS[$type][self::FILTER_KEY_SUBJECT], true)
               && in_array($value, self::FILTERS[$type][self::FILTER_KEY_CONDITION], true);
    }
}
