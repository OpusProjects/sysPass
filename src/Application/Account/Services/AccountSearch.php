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

namespace SP\Application\Account\Services;

use SP\Domain\Core\Exceptions\NoSuchItemException;
use Exception;
use SP\Application\Application;
use SP\Domain\Account\Dtos\AccountSearchFilterDto;
use SP\Domain\Account\Models\AccountSearchView as AccountSearchViewModel;
use SP\Domain\Account\Ports\AccountSearchConstants;
use SP\Domain\Account\Ports\AccountSearchRepository;
use SP\Application\Account\Ports\AccountSearchService;
use SP\Domain\Account\Services\Builders\AccountSearchTokenizer;
use SP\Domain\Common\Providers\Filter;
use SP\Domain\Common\Services\Service;
use SP\Domain\User\Models\UserGroup as UserGroupModel;
use SP\Application\User\Ports\UserGroupService;
use SP\Application\User\Ports\UserService;
use SP\Domain\Common\Dtos\QueryResult;

use function SP\processException;

/**
 * Class AccountSearch
 */
final class AccountSearch extends Service implements AccountSearchService
{
    /**
     * @param UserGroupService<UserGroupModel> $userGroupService
     */
    public function __construct(
        Application                              $application,
        private readonly UserService             $userService,
        private readonly UserGroupService        $userGroupService,
        private readonly AccountSearchRepository $accountSearchRepository
    ) {
        parent::__construct($application);
    }

    /**
     * Process the search results
     *
     * @template T of AccountSearchViewModel
     * @param AccountSearchFilterDto $accountSearchFilter
     * @return QueryResult<T>
     */
    public function getByFilter(AccountSearchFilterDto $accountSearchFilter): QueryResult
    {
        // Not empty(): PHP reads the string "0" as empty, and an account search for 0 is a search
        // like any other. Dropping it here left the request with no text filter at all, so it came
        // back as the whole unfiltered list rather than as no matches.
        if (($txtSearch = $accountSearchFilter->getTxtSearch()) !== null && $txtSearch !== '') {
            $tokens = (new AccountSearchTokenizer())->tokenizeFrom($txtSearch);

            if (null !== $tokens) {
                // Only when the text names one: the API takes the operator as a parameter too, and a
                // text without `op:` is not asking to undo it.
                if ($tokens->getOperator() !== null) {
                    $accountSearchFilter->setFilterOperator($tokens->getOperator());
                }

                $accountSearchFilter->setCleanTxtSearch($tokens->getSearch());

                $this->processFilterItems($tokens->getItems());
                $this->processFilterConditions($tokens->getConditions());
            }
        }

        return $this->accountSearchRepository->getByFilter($accountSearchFilter);
    }

    /**
     * @param array<string, string> $filters
     */
    private function processFilterItems(array $filters): void
    {
        foreach ($filters as $filter => $text) {
            try {
                switch ($filter) {
                    case AccountSearchConstants::FILTER_USER_NAME:
                        try {
                            $userData = $this->userService->getByLogin(Filter::safeSearchString($text));
                            $userId = $userData->getId() ?? 0;
                            $userGroupId = $userData->getUserGroupId() ?? 0;
                        } catch (NoSuchItemException) {
                            // Nobody by that name reaches any account. No id is 0, so the filter
                            // matches nothing; leaving it out listed every account instead.
                            $userId = 0;
                            $userGroupId = 0;
                        }

                        $this->accountSearchRepository->withFilterForUser($userId, $userGroupId);
                        break;
                    case AccountSearchConstants::FILTER_OWNER:
                        $this->accountSearchRepository->withFilterForOwner($text);
                        break;
                    case AccountSearchConstants::FILTER_GROUP_NAME:
                        try {
                            $groupId = $this->userGroupService
                                ->getByName(Filter::safeSearchString($text))
                                ->getId() ?? 0;
                        } catch (NoSuchItemException) {
                            // As for the user above: an unknown group has no accounts.
                            $groupId = 0;
                        }

                        $this->accountSearchRepository->withFilterForGroup($groupId);
                        break;
                    case AccountSearchConstants::FILTER_MAIN_GROUP:
                        $this->accountSearchRepository->withFilterForMainGroup($text);
                        break;
                    case AccountSearchConstants::FILTER_FILE_NAME:
                        $this->accountSearchRepository->withFilterForFile($text);
                        break;
                    case AccountSearchConstants::FILTER_ACCOUNT_ID:
                        $this->accountSearchRepository->withFilterForAccountId((int)$text);
                        break;
                    case AccountSearchConstants::FILTER_CLIENT_NAME:
                        $this->accountSearchRepository->withFilterForClient($text);
                        break;
                    case AccountSearchConstants::FILTER_CATEGORY_NAME:
                        $this->accountSearchRepository->withFilterForCategory($text);
                        break;
                    case AccountSearchConstants::FILTER_ACCOUNT_NAME_REGEX:
                        $this->accountSearchRepository->withFilterForAccountNameRegex($text);
                        break;
                }
            } catch (Exception $e) {
                processException($e);
            }
        }
    }

    /**
     * @param string[] $filters
     */
    private function processFilterConditions(array $filters,): void
    {
        foreach ($filters as $filter) {
            switch ($filter) {
                case AccountSearchConstants::FILTER_IS_EXPIRED:
                    $this->accountSearchRepository->withFilterForIsExpired();
                    break;
                case AccountSearchConstants::FILTER_NOT_EXPIRED:
                    $this->accountSearchRepository->withFilterForIsNotExpired();
                    break;
                case AccountSearchConstants::FILTER_IS_PRIVATE:
                    $userData = $this->context->getUserData();
                    $this->accountSearchRepository->withFilterForIsPrivate(
                        $userData->id ?? 0,
                        $userData->userGroupId ?? 0
                    );
                    break;
                case AccountSearchConstants::FILTER_NOT_PRIVATE:
                    $this->accountSearchRepository->withFilterForIsNotPrivate();
                    break;
            }
        }
    }
}
