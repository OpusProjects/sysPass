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

namespace SP\Infrastructure\Adapter\In\Web\Controllers\ConfigLdap;

use SP\Application\User\Ports\UserProfileService;
use SP\Application\Application;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Auth\Providers\Ldap\LdapException;
use SP\Domain\Auth\Providers\Ldap\LdapParams;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\UnauthorizedPageException;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\Exceptions\ValidationException;
use SP\Domain\Import\Dtos\LdapImportParamsDto;
use SP\Application\Import\Ports\LdapImportService;
use SP\Infrastructure\Adapter\In\Web\Controllers\SimpleControllerBase;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\SimpleControllerHelper;

use function SP\__;
use function SP\__u;

/**
 * Class ImportController
 */
final class ImportController extends SimpleControllerBase
{
    public function __construct(
        Application                        $application,
        SimpleControllerHelper             $simpleControllerHelper,
        private readonly LdapImportService $ldapImportService,
        private readonly UserProfileService $userProfileService
    ) {
        parent::__construct($application, $simpleControllerHelper);
    }

    /**
     * @throws ValidationException
     * @throws LdapException
     * @throws SPException
     */
    #[Action(ResponseType::JSON)]
    public function importAction(): ActionResponse
    {
        if ($this->configData->isDemoEnabled()) {
            return ActionResponse::warning(__u('Ey, this is a DEMO!!'));
        }

        [$ldapImportParams, $checkImportGroups] = $this->getImportParams();

        $ldapParams = LdapParams::fromRequest($this->request, $this->configData);

        $this->eventDispatcher->notify(new Event('import.ldap.start', $this, EventMessage::build(__u('LDAP Import'))));

        $userImportResults = $this->ldapImportService->importUsers($ldapParams, $ldapImportParams);
        $totalObjects = $userImportResults->getTotalObjects();

        if ($checkImportGroups === true) {
            $groupsImportResults = $this->ldapImportService->importGroups($ldapParams, $ldapImportParams);
            $totalObjects += $groupsImportResults->getTotalObjects();
        }

        $this->eventDispatcher->notify(new Event('import.ldap.end', $this, EventMessage::build(__u('Import finished'))));

        if ($totalObjects === 0) {
            throw SPException::warning(__u('There aren\'t any objects to synchronize'));
        }

        return ActionResponse::ok(
            __u('LDAP users import finished'),
            [
                sprintf(
                    __('Imported users: %d / %d'),
                    $userImportResults->getSyncedObjects(),
                    $userImportResults->getTotalObjects()
                ),
                sprintf(__('Errors: %d'), $userImportResults->getErrorObjects()),
            ]
        );
    }

    /**
     * @return array{0: LdapImportParamsDto, 1: bool}
     * @throws ValidationException
     */
    private function getImportParams(): array
    {
        $ldapImportParams = new LdapImportParamsDto(
            $this->request->analyzeInt('ldap_defaultgroup'),
            $this->request->analyzeInt('ldap_defaultprofile'),
            $this->request->analyzeString('ldap_login_attribute'),
            $this->request->analyzeString('ldap_username_attribute'),
            $this->request->analyzeString('ldap_groupname_attribute'),
            $this->request->analyzeString('ldap_import_filter')
        );

        $checkImportGroups = $this->request->analyzeBool('ldap_import_groups', false);

        if ((empty($ldapImportParams->getLoginAttribute())
             || empty($ldapImportParams->getUserNameAttribute())
             || empty($ldapImportParams->getDefaultUserGroup())
             || empty($ldapImportParams->getDefaultUserProfile()))
            || ($checkImportGroups === true && empty($ldapImportParams->getUserGroupNameAttribute()))
        ) {
            throw ValidationException::error(__u('Wrong LDAP parameters'));
        }

        return [$ldapImportParams, $checkImportGroups];
    }

    /**
     * @throws SessionTimeout
     * @throws UnauthorizedPageException
     * @throws SPException
     */
    protected function initialize(): void
    {
        $this->checks();
        $this->checkAccess(AclActionsInterface::CONFIG_LDAP);

        // This action creates sysPass users, with a profile the caller names in the request, so it
        // needs the permission that creating a user needs. CONFIG_LDAP answers isConfigGeneral()
        // and USER_CREATE answers isMgmUsers(), and a profile is thirty independent booleans —
        // none of them implies another. Without this, "may configure the LDAP connection" reached
        // "may create a user holding any existing profile", including one with mgmUsers itself.
        $this->checkAccess(AclActionsInterface::USER_CREATE);

        // ...and the profile every imported user is given has to be one this administrator could
        // have granted by hand. See ConfigLdap\SaveController: USER_CREATE is "may create users",
        // not "may grant this much".
        $this->userProfileService->assertAssignableBy(
            $this->request->analyzeInt('ldap_defaultprofile') ?? 0
        );

        $this->extensionChecker->checkLdap(true);
    }
}
