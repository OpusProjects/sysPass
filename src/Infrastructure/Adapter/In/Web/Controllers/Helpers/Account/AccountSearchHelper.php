<?php
/*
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

namespace SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\Account;

use SP\Application\Application;
use SP\Domain\Account\Adapters\AccountSearchItem;
use SP\Domain\Account\Dtos\AccountSearchFilterDto;
use SP\Domain\Account\Ports\AccountSearchConstants;
use SP\Application\Account\Ports\AccountSearchService;
use SP\Application\Category\Ports\CategoryService;
use SP\Domain\Category\Models\Category as CategoryModel;
use SP\Application\Client\Ports\ClientService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\UI\ThemeInterface;
use SP\Domain\Http\Ports\RequestService;
use SP\Application\Tag\Ports\TagService;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\User\Models\UserPreferences;
use SP\Infrastructure\Adapter\In\Web\DataGrid\Action\DataGridAction;
use SP\Infrastructure\Adapter\In\Web\DataGrid\Action\DataGridActionSearch;
use SP\Infrastructure\Adapter\In\Web\DataGrid\DataGrid;
use SP\Infrastructure\Adapter\In\Web\DataGrid\DataGridData;
use SP\Infrastructure\Adapter\In\Web\DataGrid\DataGridSort;
use SP\Infrastructure\Adapter\In\Web\DataGrid\Layout\DataGridHeaderSort;
use SP\Infrastructure\Adapter\In\Web\DataGrid\Layout\DataGridPager;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\HelperBase;
use SP\Domain\Common\Adapters\SelectItemAdapter;
use SP\Infrastructure\Adapter\In\Web\View\TemplateInterface;

use function SP\__;
use function SP\getElapsedTime;

/**
 * Class AccountSearch
 *
 * @package SP\Infrastructure\Adapter\In\Web\Controllers\Helpers
 */
final class AccountSearchHelper extends HelperBase
{
    /**
     * @var bool Indicates whether account filtering is active
     */
    private bool $filterOn = false;
    private bool $isAjax   = false;
    private float $queryTimeStart;
    private bool                    $isIndex;
    private ?AccountSearchFilterDto $accountSearchFilter = null;

    /**
     * @param CategoryService<CategoryModel> $categoryService
     */
    public function __construct(
        Application                           $application,
        TemplateInterface                     $template,
        RequestService                        $request,
        private readonly ClientService        $clientService,
        private readonly CategoryService      $categoryService,
        private readonly TagService           $tagService,
        private readonly AccountSearchService $accountSearchService,
        private readonly AccountActionsHelper $accountActionsHelper,
        private readonly AccountSearchData    $accountSearchData,
        private readonly AclInterface         $acl,
        private readonly ThemeInterface       $theme
    ) {
        parent::__construct($application, $template, $request);

        $this->queryTimeStart = microtime(true);
        $this->isIndex = $this->request->analyzeString('r') ===
                         $this->acl->getRouteFor(AclActionsInterface::ACCOUNT);
        $this->setVars();
    }

    /**
     * Set the variables required by the templates
     */
    private function setVars(): void
    {
        $userData = $this->context->getUserData();

        $this->view->assign('isAdmin', $userData->isAdminApp || $userData->isAdminAcc);

        $profileData = $this->context->getUserProfile() ?? new ProfileData();

        $this->view->assign(
            'showGlobalSearch',
            $this->configData->isGlobalSearch() && $profileData->isAccGlobalSearch()
        );

        $this->accountSearchFilter = $this->getFilters();

        $this->view->assign('searchCustomer', $this->accountSearchFilter->getClientId());
        $this->view->assign('searchCategory', $this->accountSearchFilter->getCategoryId());
        $this->view->assign('searchTags', $this->accountSearchFilter->getTagsId());
        $this->view->assign('searchTxt', $this->accountSearchFilter->getTxtSearch());
        $this->view->assign('searchGlobal', $this->accountSearchFilter->getGlobalSearch());
        $this->view->assign('searchFavorites', $this->accountSearchFilter->isSearchFavorites());
        $this->view->assign('searchRoute', $this->acl->getRouteFor(AclActionsInterface::ACCOUNT_SEARCH));
        $this->view->assign('favoriteRouteOn', $this->acl->getRouteFor(AclActionsInterface::ACCOUNT_FAVORITE_ADD));
        $this->view->assign('favoriteRouteOff', $this->acl->getRouteFor(AclActionsInterface::ACCOUNT_FAVORITE_DELETE));
        $this->view->assign('viewAccountRoute', $this->acl->getRouteFor(AclActionsInterface::ACCOUNT_VIEW));
    }

    /**
     * Set search filters
     *
     * @return AccountSearchFilterDto
     */
    private function getFilters(): AccountSearchFilterDto
    {
        $accountSearchFilter = $this->context->getSearchFilters();

        // Return search filters from session if accessed from menu
        if ($accountSearchFilter !== null && $this->isIndex) {
            return $accountSearchFilter;
        }

        $userPreferences = $this->context->getUserData()->preferences ?? new UserPreferences();
        $limitCount = $userPreferences->getResultsPerPage() > 0
            ? $userPreferences->getResultsPerPage()
            : $this->configData->getAccountCount();

        $accountSearchFilter = new AccountSearchFilterDto();
        $accountSearchFilter->setSortKey($this->request->analyzeInt('skey', 0));
        $accountSearchFilter->setSortOrder($this->request->analyzeInt('sorder', 0));
        $accountSearchFilter->setLimitStart($this->request->analyzeInt('start', 0));
        $accountSearchFilter->setLimitCount($this->request->analyzeInt('rpp', $limitCount));
        $accountSearchFilter->setGlobalSearch($this->request->analyzeBool('gsearch', false));
        $accountSearchFilter->setClientId($this->request->analyzeInt('client'));
        $accountSearchFilter->setCategoryId($this->request->analyzeInt('category'));
        $accountSearchFilter->setTagsId($this->request->analyzeArray('tags', null, []));
        $accountSearchFilter->setSearchFavorites($this->request->analyzeBool('searchfav', false));
        $accountSearchFilter->setTxtSearch($this->request->analyzeString('search'));
        $accountSearchFilter->setSortViews($userPreferences->isSortViews());

        return $accountSearchFilter;
    }

    /**
     * Get the data for the search box
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getSearchBox(): void
    {
        $this->view->addTemplate('search-searchbox');

        $clients = $this->clientService->getAllForUser();
        $categories = $this->categoryService->getAll();
        $tags = $this->tagService->getAll();

        // The search is remembered, and what it looks for may have been deleted since. The form cannot
        // show it, so the list would be empty with no visible reason.
        $getIds = static fn(array $items) => array_map(static fn($item) => (int)$item->getId(), $items);

        if (!in_array($this->accountSearchFilter->getClientId(), $getIds($clients), true)) {
            $this->accountSearchFilter->setClientId(null);
        }

        if (!in_array($this->accountSearchFilter->getCategoryId(), $getIds($categories), true)) {
            $this->accountSearchFilter->setCategoryId(null);
        }

        $this->accountSearchFilter->setTagsId(
            array_values(array_intersect($this->accountSearchFilter->getTagsId() ?? [], $getIds($tags)))
        );

        $this->view->assign(
            'clients',
            SelectItemAdapter::factory($clients)
                             ->getItemsFromModelSelected(
                                 [$this->accountSearchFilter->getClientId()]
                             )
        );
        $this->view->assign(
            'categories',
            SelectItemAdapter::factory($categories)
                             ->getItemsFromModelSelected([$this->accountSearchFilter->getCategoryId()])
        );
        $this->view->assign(
            'tags',
            SelectItemAdapter::factory($tags)
                             ->getItemsFromModelSelected($this->accountSearchFilter->getTagsId())
        );
    }

    /**
     * Get the results of a search
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function getAccountSearch(): void
    {
        $this->view->addTemplate('search-index');

        $this->view->assign('isAjax', $this->isAjax);

        $this->filterOn = ($this->accountSearchFilter->getSortKey() > 1
                           || $this->accountSearchFilter->getClientId()
                           || $this->accountSearchFilter->getCategoryId()
                           || $this->accountSearchFilter->getTagsId()
                           || $this->accountSearchFilter->getTxtSearch()
                           || $this->accountSearchFilter->isSearchFavorites()
                           || $this->accountSearchFilter->isSortViews());

        $userPreferences = $this->context->getUserData()->preferences ?? new UserPreferences();

        AccountSearchItem::$accountLink = $userPreferences->isAccountLink();
        AccountSearchItem::$topNavbar = $userPreferences->isTopNavbar();
        AccountSearchItem::$optionalActions = $userPreferences->isOptionalActions();
        AccountSearchItem::$wikiEnabled = $this->configData->isWikiEnabled();
        AccountSearchItem::$dokuWikiEnabled = $this->configData->isDokuwikiEnabled();
        AccountSearchItem::$publicLinkEnabled = $this->configData->isPublinksEnabled();
        AccountSearchItem::$isDemoMode = $this->configData->isDemoEnabled();
        AccountSearchItem::$showTags = $userPreferences->isShowAccountSearchFilters();

        if (AccountSearchItem::$wikiEnabled) {
            $wikiFilter = array_map(
                static function ($value) {
                    return preg_quote($value, '/');
                },
                $this->configData->getWikiFilter()
            );

            $this->view->assign(
                'wikiFilter',
                implode('|', $wikiFilter)
            );
            $this->view->assign(
                'wikiPageUrl',
                $this->configData->getWikiPageurl()
            );
        }

        $result = $this->accountSearchService->getByFilter($this->accountSearchFilter);
        $total = $result->getTotalNumRows();
        $limit = $this->accountSearchFilter->getLimitCount();

        // The page may be gone, as when the only account in the last one is deleted
        if ($this->accountSearchFilter->getLimitStart() > 0
            && $this->accountSearchFilter->getLimitStart() >= $total
        ) {
            $this->accountSearchFilter->setLimitStart(
                $limit > 0 && $total > 0 ? intdiv($total - 1, $limit) * $limit : 0
            );
            $result = $this->accountSearchService->getByFilter($this->accountSearchFilter);
        }

        $accountSearchData = $this->accountSearchData->buildFrom($result);
        $dataGrid = $this->getGrid();
        $dataGrid->getData()->setData($accountSearchData);
        $dataGrid->updatePager();
        $dataGrid->setTime(round(getElapsedTime($this->queryTimeStart), 5));

        // Store the search filter in the session as an object
        $this->context->setSearchFilters($this->accountSearchFilter);

        $this->view->assign('data', $dataGrid);
    }

    /**
     * Returns the array to be used in the view
     *
     * @return DataGrid
     */
    private function getGrid(): DataGrid
    {
        $icons = $this->theme->getIcons();

        $gridActionOptional = new DataGridAction();
        $gridActionOptional->setId(0);
        $gridActionOptional->setName(__('More Actions'));
        $gridActionOptional->setTitle(__('More Actions'));
        $gridActionOptional->setIcon($icons->optional());
        $gridActionOptional->setRuntimeFilter(
            AccountSearchItem::class,
            'isShowOptional'
        );
        $gridActionOptional->addData('onclick', 'account/menu');

        $gridPager = new DataGridPager();
        $gridPager->setIconPrev($icons->navPrev());
        $gridPager->setIconNext($icons->navNext());
        $gridPager->setIconFirst($icons->navFirst());
        $gridPager->setIconLast($icons->navLast());
        $gridPager->setSortKey($this->accountSearchFilter->getSortKey());
        $gridPager->setSortOrder($this->accountSearchFilter->getSortOrder());
        $gridPager->setLimitStart($this->accountSearchFilter->getLimitStart());
        $gridPager->setLimitCount($this->accountSearchFilter->getLimitCount());
        $gridPager->setOnClickFunction('account/sort');
        $gridPager->setFilterOn($this->filterOn);
        $gridPager->setSourceAction(new DataGridActionSearch(AclActionsInterface::ACCOUNT_SEARCH));

        $userPreferences = $this->context->getUserData()->preferences ?? new UserPreferences();
        $showOptionalActions = $userPreferences->isOptionalActions()
                               || $userPreferences->isResultsAsCards()
                               || (!$userPreferences->getUserId()
                                   && $this->configData->isResultsAsCards());

        $dataGrid = new DataGrid($this->theme);
        $dataGrid->setId('gridSearch');
        $dataGrid->setDataHeaderTemplate('account/search-header');
        $dataGrid->setDataRowTemplate(
            'search-rows',
            $this->view->getBase()
        );
        $dataGrid->setDataPagerTemplate(
            'datagrid-nav-full',
            'grid'
        );
        $dataGrid->setHeader($this->getHeaderSort());
        $dataGrid->addDataAction($this->accountActionsHelper->getViewAction());
        $dataGrid->addDataAction($this->accountActionsHelper->getViewPassAction());
        $dataGrid->addDataAction($this->accountActionsHelper->getCopyPassAction());
        $dataGrid->addDataAction(
            $this->accountActionsHelper->getEditAction(),
            !$showOptionalActions
        );
        $dataGrid->addDataAction(
            $this->accountActionsHelper->getCopyAction(),
            !$showOptionalActions
        );
        $dataGrid->addDataAction(
            $this->accountActionsHelper->getDeleteAction(),
            !$showOptionalActions
        );
        $dataGrid->addDataAction($this->accountActionsHelper->getRequestAction());
        $dataGrid->setPager($gridPager);
        $dataGrid->setData(new DataGridData());

        return $dataGrid;
    }

    /**
     * Return the header with the sorting fields
     *
     * @return DataGridHeaderSort
     */
    private function getHeaderSort(): DataGridHeaderSort
    {
        $icons = $this->theme->getIcons();

        $gridSortCustomer = new DataGridSort();
        $gridSortCustomer->setName(__('Client'))
                         ->setTitle(__('Sort by Client'))
                         ->setSortKey(AccountSearchConstants::SORT_CLIENT)
                         ->setIconUp($icons->up())
                         ->setIconDown($icons->down());

        $gridSortName = new DataGridSort();
        $gridSortName->setName(__('Name'))
                     ->setTitle(__('Sort by Name'))
                     ->setSortKey(AccountSearchConstants::SORT_NAME)
                     ->setIconUp($icons->up())
                     ->setIconDown($icons->down());

        $gridSortCategory = new DataGridSort();
        $gridSortCategory->setName(__('Category'))
                         ->setTitle(__('Sort by Category'))
                         ->setSortKey(AccountSearchConstants::SORT_CATEGORY)
                         ->setIconUp($icons->up())
                         ->setIconDown($icons->down());

        $gridSortLogin = new DataGridSort();
        $gridSortLogin->setName(__('User'))
                      ->setTitle(__('Sort by Username'))
                      ->setSortKey(AccountSearchConstants::SORT_LOGIN)
                      ->setIconUp($icons->up())
                      ->setIconDown($icons->down());

        $gridSortUrl = new DataGridSort();
        $gridSortUrl->setName(__('URL / IP'))
                    ->setTitle(__('Sort by URL / IP'))
                    ->setSortKey(AccountSearchConstants::SORT_URL)
                    ->setIconUp($icons->up())
                    ->setIconDown($icons->down());

        $gridHeaderSort = new DataGridHeaderSort();
        $gridHeaderSort->addSortField($gridSortCustomer)
                       ->addSortField($gridSortName)
                       ->addSortField($gridSortCategory)
                       ->addSortField($gridSortLogin)
                       ->addSortField($gridSortUrl);

        return $gridHeaderSort;
    }
}
