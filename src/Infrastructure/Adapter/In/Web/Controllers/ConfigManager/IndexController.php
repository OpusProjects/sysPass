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

namespace SP\Infrastructure\Adapter\In\Web\Controllers\ConfigManager;

use SP\Domain\Export\Dtos\BackupType;
use SP\Application\Application;
use SP\Domain\Core\Bootstrap\Path;
use SP\Domain\Core\Bootstrap\PathsContext;
use SP\Infrastructure\Crypt\CryptSessionHandler;
use SP\Domain\Core\Events\Event;
use SP\Infrastructure\Language;
use SP\Application\Account\Ports\AccountService;
use SP\Domain\Auth\Providers\Ldap\LdapMsAds;
use SP\Domain\Auth\Providers\Ldap\LdapStd;
use SP\Domain\Auth\Providers\Ldap\LdapTypeEnum;
use SP\Domain\Auth\Services\AuthException;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Common\Services\ServiceException;
use SP\Application\Config\Ports\ConfigService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\AppInfoInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Domain\Core\File\MimeType;
use SP\Domain\Core\File\MimeTypesService;
use SP\Application\Crypt\Services\TemporaryMasterPass;
use SP\Domain\Export\Dtos\BackupFile as BackupFileDto;
use SP\Infrastructure\Log\Providers\LogInterface;
use SP\Application\Notification\Services\MailEvent;
use SP\Application\User\Ports\UserGroupService;
use SP\Application\User\Ports\UserProfileService;
use SP\Application\User\Ports\UserService;
use SP\Domain\User\Models\UserGroup as UserGroupModel;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Infrastructure\Database\DatabaseUtil;
use SP\Domain\Core\Exceptions\FileException;
use SP\Infrastructure\File\FileHandler;
use SP\Infrastructure\Adapter\In\Web\Controllers\ControllerBase;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\TabsHelper;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\WebControllerHelper;
use SP\Infrastructure\Adapter\In\Web\View\Components\DataTab;
use SP\Domain\Common\Adapters\SelectItemAdapter;
use SP\Infrastructure\Util\Util;
use RuntimeException;

use function SP\__;
use function SP\__u;

/**
 * Class ConfigManagerController
 */
final class IndexController extends ControllerBase
{

    /**
     * @param UserGroupService<UserGroupModel> $userGroupService
     * @throws AuthException
     * @throws SessionTimeout
     */
    public function __construct(
        Application                         $application,
        WebControllerHelper                 $webControllerHelper,
        protected TabsHelper                $tabsHelper,
        private readonly UserService        $userService,
        private readonly UserGroupService   $userGroupService,
        private readonly UserProfileService $userProfileService,
        private readonly MimeTypesService   $mimeTypes,
        private readonly DatabaseUtil       $databaseUtil,
        private readonly ConfigService      $configService,
        private readonly AccountService     $accountService,
        private readonly PathsContext       $pathsContext
    ) {
        parent::__construct($application, $webControllerHelper);

        $this->checkLoggedIn();
    }


    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     * @throws ServiceException
     */
    #[Action(ResponseType::PLAIN_TEXT)]
    public function indexAction(): ActionResponse
    {
        return ActionResponse::ok($this->getGridTabs());
    }

    /**
     * Returns a tabbed grid with items
     *
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     * @throws ServiceException
     */
    protected function getGridTabs(): string
    {
        if ($this->checkAccess(AclActionsInterface::CONFIG_GENERAL)) {
            $this->tabsHelper->addTab($this->getConfigGeneral());
            $this->tabsHelper->addTab($this->getSecurityConfig());
            $this->tabsHelper->addTab($this->getEventsConfig());
            $this->tabsHelper->addTab($this->getAuthConfig());
        }

        if ($this->checkAccess(AclActionsInterface::CONFIG_ACCOUNT)) {
            $this->tabsHelper->addTab($this->getAccountConfig());
        }

        if ($this->checkAccess(AclActionsInterface::CONFIG_WIKI)) {
            $this->tabsHelper->addTab($this->getWikiConfig());
        }

        if ($this->checkAccess(AclActionsInterface::CONFIG_LDAP)) {
            $this->tabsHelper->addTab($this->getLdapConfig());
        }

        if ($this->checkAccess(AclActionsInterface::CONFIG_MAIL)) {
            $this->tabsHelper->addTab($this->getMailConfig());
        }

        if ($this->checkAccess(AclActionsInterface::CONFIG_CRYPT)) {
            $this->tabsHelper->addTab($this->getEncryptionConfig());
        }

        if ($this->checkAccess(AclActionsInterface::CONFIG_BACKUP)) {
            $this->tabsHelper->addTab($this->getBackupConfig());
        }

        if ($this->checkAccess(AclActionsInterface::CONFIG_IMPORT)) {
            $this->tabsHelper->addTab($this->getImportConfig());
        }

        if ($this->checkAccess(AclActionsInterface::CONFIG_GENERAL)) {
            $this->tabsHelper->addTab($this->getInfo());
        }


        $this->eventDispatcher->notify(new Event('show.config', $this));

        $this->tabsHelper->renderTabs(
            $this->acl->getRouteFor(AclActionsInterface::CONFIG),
            $this->request->analyzeInt('tabIndex', 0)
        );

        return $this->render();
    }

    /**
     * @return DataTab
     * @throws ConstraintException
     * @throws QueryException
     */
    protected function getConfigGeneral(): DataTab
    {
        $template = clone $this->view;
        $template->addTemplate('general');

        $template->assign(
            'langs',
            SelectItemAdapter::factory(
                Language::getAvailableLanguages()
            )->getItemsFromArraySelected([$this->configData->getSiteLang()])
        );
        $template->assign(
            'themes',
            SelectItemAdapter::factory(
                $this->theme->getAvailable()
            )->getItemsFromArraySelected([$this->configData->getSiteTheme()])
        );
        $template->assign(
            'isDemoMode',
            $this->configData->isDemoEnabled()
            && !$this->userDto->isAdminApp
        );
        $template->assign(
            'isDisabled',
            $this->configData->isDemoEnabled()
            && !$this->userDto->isAdminApp ? 'disabled' : ''
        );
        $template->assign('curlIsAvailable', $this->extensionChecker->checkCurl());

        return new DataTab(__('General'), $template);
    }

    protected function getSecurityConfig(): DataTab
    {
        $template = clone $this->view;
        $template->addTemplate('security');

        return new DataTab(__('Security'), $template);
    }

    protected function getEventsConfig(): DataTab
    {
        $template = clone $this->view;
        $template->addTemplate('events');

        $events = array_merge(LogInterface::EVENTS, $this->configData->getLogEvents());

        sort($events, SORT_STRING);

        $template->assign(
            'logEvents',
            SelectItemAdapter::factory($events)
                             ->getItemsFromArraySelected(
                                 $this->configData->getLogEvents(),
                                 true
                             )
        );

        return new DataTab(__('Logs'), $template);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    protected function getAuthConfig(): DataTab
    {
        $template = clone $this->view;
        $template->addTemplate('auth');

        $template->assign(
            'userGroups',
            SelectItemAdapter::factory($this->userGroupService->getAll())->getItemsFromModel()
        );
        $template->assign(
            'userProfiles',
            SelectItemAdapter::factory($this->userProfileService->getAll())->getItemsFromModel()
        );

        return new DataTab(__('Authentication'), $template);
    }

    /**
     * @return DataTab
     */
    protected function getAccountConfig(): DataTab
    {
        $template = clone $this->view;
        $template->addTemplate('accounts');
        $template->assign('gdIsAvailable', $this->extensionChecker->checkGd());

        $mimeTypesAvailable = array_map(
            static fn(MimeType $mimeType) => $mimeType->getType(),
            $this->mimeTypes->getMimeTypes()
        );

        $mimeTypes = SelectItemAdapter::factory(
            array_merge($mimeTypesAvailable, $this->configData->getFilesAllowedMime())
        );

        $template->assign(
            'mimeTypes',
            $mimeTypes->getItemsFromArraySelected(
                $this->configData->getFilesAllowedMime(),
                true
            )
        );

        return new DataTab(__('Accounts'), $template);
    }

    /**
     * @return DataTab
     */
    protected function getWikiConfig(): DataTab
    {
        $template = clone $this->view;
        $template->addTemplate('wiki');
        $template->addTemplate('wiki-dokuwiki');

        $template->assign(
            'curlIsAvailable',
            $this->extensionChecker->checkCurl()
        );

        return new DataTab(__('Wiki'), $template);
    }

    /**
     * @return DataTab
     * @throws ConstraintException
     * @throws QueryException
     */
    protected function getLdapConfig(): DataTab
    {
        $template = clone $this->view;
        $template->addTemplate('ldap');

        $template->assign(
            'ldapIsAvailable',
            $this->extensionChecker->checkLdap()
        );
        $template->assign(
            'userGroups',
            SelectItemAdapter::factory($this->userGroupService->getAll())->getItemsFromModel()
        );
        $template->assign(
            'userProfiles',
            SelectItemAdapter::factory($this->userProfileService->getAll())->getItemsFromModel()
        );

        $serverTypes = [
            LdapTypeEnum::STD->value => 'Standard',
            LdapTypeEnum::ADS->value => 'Active Directory',
        ];

        $template->assign(
            'serverTypes',
            SelectItemAdapter::factory($serverTypes)
                             ->getItemsFromArraySelected([$this->configData->getLdapType()])
        );

        $userAttributes = array_merge(
            LdapStd::DEFAULT_FILTER_USER_ATTRIBUTES,
            LdapMsAds::DEFAULT_FILTER_USER_ATTRIBUTES,
            $this->configData->getLdapFilterUserAttributes()
        );

        $template->assign(
            'userAttributes',
            SelectItemAdapter::factory(array_unique($userAttributes))
                             ->getItemsFromArraySelected($this->configData->getLdapFilterUserAttributes(), true)
        );

        $groupAttributes = array_merge(
            LdapStd::DEFAULT_FILTER_GROUP_ATTRIBUTES,
            LdapMsAds::DEFAULT_FILTER_GROUP_ATTRIBUTES,
            $this->configData->getLdapFilterGroupAttributes()
        );

        $template->assign(
            'groupAttributes',
            SelectItemAdapter::factory(array_unique($groupAttributes))
                             ->getItemsFromArraySelected($this->configData->getLdapFilterGroupAttributes(), true)
        );

        return new DataTab(__('LDAP'), $template);
    }

    /**
     * @return DataTab
     * @throws ConstraintException
     * @throws QueryException
     */
    protected function getMailConfig(): DataTab
    {
        $template = clone $this->view;
        $template->addTemplate('mail');

        $template->assign('mailSecurity', ['SSL', 'TLS']);
        $template->assign(
            'userGroups',
            SelectItemAdapter::factory($this->userGroupService->getAll())->getItemsFromModel()
        );
        $template->assign(
            'userProfiles',
            SelectItemAdapter::factory($this->userProfileService->getAll())->getItemsFromModel()
        );

        $mailEvents = $this->configData->getMailEvents() ?? [];

        $events = array_merge(MailEvent::EVENTS, $mailEvents);

        sort($events, SORT_STRING);

        $template->assign(
            'mailEvents',
            SelectItemAdapter::factory($events)
                             ->getItemsFromArraySelected(
                                 $mailEvents,
                                 true
                             )
        );

        return new DataTab(__('Mail'), $template);
    }

    /**
     * @return DataTab
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     * @throws ServiceException
     */
    protected function getEncryptionConfig(): DataTab
    {
        $template = clone $this->view;
        $template->addTemplate('encryption');

        $numAccounts = $this->accountService->getTotalNumAccounts();
        $template->assign('numAccounts', $numAccounts);

        $template->assign(
            'lastUpdateMPass',
            $this->configService->getByParam('lastupdatempass', 0)
        );

        $template->assign(
            'tempMasterPassTime',
            $this->configService->getByParam(TemporaryMasterPass::PARAM_TIME, 0)
        );
        $template->assign(
            'tempMasterMaxTime',
            $this->configService->getByParam(TemporaryMasterPass::PARAM_MAX_TIME, 0)
        );

        $tempMasterAttempts = sprintf(
            '%d/%d',
            $this->configService->getByParam(TemporaryMasterPass::PARAM_ATTEMPTS, 0),
            TemporaryMasterPass::MAX_ATTEMPTS
        );

        $template->assign('tempMasterAttempts', $tempMasterAttempts);
        $template->assign('tempMasterPass', $this->session->takeTemporaryMasterPass());

        $template->assign(
            'userGroups',
            SelectItemAdapter::factory($this->userGroupService->getAll())->getItemsFromModel()
        );

        return new DataTab(__('Encryption'), $template);
    }

    /**
     * @return DataTab
     */
    protected function getBackupConfig(): DataTab
    {
        $template = clone $this->view;
        $template->addTemplate('backup');
        $template->assign(
            'pharIsAvailable',
            $this->extensionChecker->checkPhar()
        );

        $template->assign('siteName', AppInfoInterface::APP_NAME);

        // FileHandler extends SplFileObject and opens the file on construction, so a
        // missing backup/export file throws a RuntimeException — build inside the try.
        try {
            $backupAppFile = $this->existingBackup(BackupType::app);
            $backupDbFile = $this->existingBackup(BackupType::db);
            $backupAppFile->checkFileExists();
            $backupDbFile->checkFileExists();

            $template->assign('hasBackup', true);
            $template->assign(
                'lastBackupTime',
                date('r', $backupAppFile->getFileTime())
            );
        } catch (FileException | RuntimeException) {
            $template->assign('hasBackup', false);
            $template->assign(
                'lastBackupTime',
                __('There aren\'t any backups available')
            );
        }

        try {
            $exportFile = new FileHandler(
                BackupFileDto::existingExport($this->configData->getExportHash(), $this->pathsContext[Path::BACKUP])
                ?? throw new FileException(__u('No export file found'))
            );
            $exportFile->checkFileExists();

            $template->assign('hasExport', true);
            $template->assign(
                'lastExportTime',
                date('r', $exportFile->getFileTime())
            );
        } catch (FileException | RuntimeException) {
            $template->assign('hasExport', false);
            $template->assign(
                'lastExportTime',
                __('No export file found')
            );
        }

        return new DataTab(__('Backup'), $template);
    }

    /**
     * An archive of the last backup
     *
     * @throws FileException
     */
    private function existingBackup(BackupType $backupType): FileHandler
    {
        return new FileHandler(
            BackupFileDto::existing($backupType, $this->configData->getBackupHash(), $this->pathsContext[Path::BACKUP])
            ?? throw new FileException(__u('No backup available'))
        );
    }

    /**
     * @return DataTab
     * @throws ConstraintException
     * @throws QueryException
     */
    protected function getImportConfig(): DataTab
    {
        $template = clone $this->view;
        $template->addTemplate('import');

        $template->assign(
            'userGroups',
            SelectItemAdapter::factory($this->userGroupService->getAll())
                ->getItemsFromModelSelected([$this->userDto->userGroupId])
        );
        $template->assign(
            'users',
            SelectItemAdapter::factory($this->userService->getAll())
                ->getItemsFromModelSelected([$this->userDto->id])
        );

        return new DataTab(__('Import Accounts'), $template);
    }

    /**
     * @return DataTab
     * @throws ServiceException
     * @throws NoSuchItemException
     */
    protected function getInfo(): DataTab
    {
        $template = clone $this->view;
        $template->addTemplate('info');

        $template->assign('dbInfo', $this->databaseUtil->getDBinfo());
        $template->assign('dbName', ($this->configData->getDbName() ?? '') . '@' . ($this->configData->getDbHost() ?? ''));
        $template->assign(
            'configBackupDate',
            date('r', $this->configService->getByParam('config_backup_date', 0))
        );
        $template->assign(
            'locale',
            Language::$localeStatus ?: sprintf('%s (%s)', $this->configData->getSiteLang(), __('Not installed'))
        );
        $template->assign('securedSession', CryptSessionHandler::$isSecured);
        $template->assign(
            'missingExtensions',
            $this->extensionChecker->getMissing()
        );
        $template->assign('downloadRate', round(Util::getMaxDownloadChunk() / 1024 / 1024));

        $isDemo = $this->configData->isDemoEnabled();

        $template->assign(
            'downloadConfigBackup',
            !$isDemo && $this->userDto->isAdminApp
        );
        $template->assign(
            'downloadLog',
            !$isDemo && is_readable($this->pathsContext[Path::LOG_FILE]) && $this->userDto->isAdminApp
        );

        return new DataTab(__('Information'), $template);
    }

    public function getTabsHelper(): TabsHelper
    {
        return $this->tabsHelper;
    }
}
