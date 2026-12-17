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

namespace SP\Application\Crypt\Services;

use Exception;
use SP\Application\Application;
use SP\Domain\Crypt\Hash;
use SP\Application\Account\Ports\AccountMasterPasswordService;
use SP\Domain\Common\Ports\Repository;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Application\Config\Ports\ConfigService;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\InvalidArgumentException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Crypt\Dtos\UpdateMasterPassRequest;
use SP\Application\Crypt\Ports\MasterPassService;
use SP\Application\CustomField\Ports\CustomFieldCryptService;
use SP\Domain\Core\Exceptions\NoSuchItemException;

use function SP\__u;
use function SP\processException;

/**
 * Class MasterPass
 */
final class MasterPass extends Service implements MasterPassService
{
    public const PARAM_MASTER_PASS_TIME = 'lastupdatempass';
    public const PARAM_MASTER_PASS_HASH = 'masterPwd';

    /**
     * The shortest master password accepted, in characters
     */
    public const MIN_LENGTH = 11;

    public function __construct(
        Application                                   $application,
        private readonly ConfigService                $configService,
        private readonly AccountMasterPasswordService $accountMasterPasswordService,
        private readonly CustomFieldCryptService      $customFieldCryptService,
        private readonly Repository                   $repository
    ) {
        parent::__construct($application);
    }

    /**
     * @inheritDoc
     */
    public function checkUserUpdateMPass(int $userMPassTime): bool
    {
        try {
            return $userMPassTime >= (int)$this->configService->getByParam(self::PARAM_MASTER_PASS_TIME, '0');
        } catch (ServiceException|NoSuchItemException $e) {
            processException($e);
        }

        return true;
    }

    /**
     * @inheritDoc
     */
    public function checkMasterPassword(string $masterPassword): bool
    {
        try {
            return Hash::checkHashKey(
                $masterPassword,
                $this->configService->getByParam(self::PARAM_MASTER_PASS_HASH)
            );
        } catch (ServiceException|NoSuchItemException $e) {
            processException($e);
        }

        return false;
    }

    /**
     * Refuse a master password shorter than MIN_LENGTH characters.
     *
     * Every account secret is sealed with the master password, so its minimum is the floor under
     * the whole vault. The installer enforced it and nothing else did: the web's encryption
     * settings (both the full rotation and the "hash only" option) and `sp:updateMasterPassword`
     * accepted any non-empty value, so an installation could be re-keyed to `a` the day after it
     * was set up. The installer also measured it with strlen(), in bytes, so four CJK characters
     * (twelve bytes) passed a rule that promises eleven characters.
     *
     * @throws InvalidArgumentException
     */
    public static function assertLongEnough(?string $masterPassword): void
    {
        if (mb_strlen($masterPassword ?? '') < self::MIN_LENGTH) {
            throw new InvalidArgumentException(
                __u('Master password too short'),
                SPException::ERROR,
                sprintf(__u('The Master Password length need to be at least %d characters'), self::MIN_LENGTH)
            );
        }
    }

    /**
     * Re-encrypts everything under a new master password, or leaves it all as it was.
     *
     * The hash belongs inside the transaction with the secrets it describes. The three
     * re-encryption passes were already rolled back together, but the hash was stored afterwards,
     * so a failure in those two writes — or a process that stopped between them — left every
     * account, history row and custom field re-keyed to the new password while the application
     * went on believing the old one. `checkMasterPassword()` compares against that hash, so the
     * new password is refused and the old one opens nothing: an instance nobody can unlock, and no
     * way back without editing the database by hand.
     *
     * The ordering was not a choice between which half to save. `transactionAware()` runs on the
     * shared `Database`, so these writes join the same transaction as the re-encryption, and the
     * rotation either happens or does not.
     *
     * @throws Exception
     */
    public function changeMasterPassword(UpdateMasterPassRequest $request): void
    {
        // Demo mode refuses the rotation outright, rather than performing part of it.
        //
        // `AccountMasterPassword::processAccounts()` used to skip every account here and report
        // them all as done, on the stated grounds that a demo visitor driving this flow must not
        // re-key anybody's accounts. But only that half stood still: the custom fields were
        // re-encrypted to the new password, and the hash below was written, so the application
        // ended up believing a password that opened nothing. Every account secret on the instance
        // became unreadable — the precise failure the hash-inside-the-transaction fix was about,
        // reached from the other side.
        //
        // The web has always refused before getting this far. `sp:updateMasterPassword` had no
        // such guard, so the CLI was a live route to it. The refusal belongs here, where every
        // door reaches it.
        if ($this->config->getConfigData()->isDemoEnabled()) {
            throw ServiceException::error(__u('Ey, this is a DEMO!!'));
        }

        self::assertLongEnough($request->getNewMasterPass());

        $this->repository->transactionAware(
            function () use ($request) {
                $this->accountMasterPasswordService->updateMasterPassword($request);
                $this->accountMasterPasswordService->updateHistoryMasterPassword($request);
                $this->customFieldCryptService->updateMasterPassword($request);

                $this->updateConfig($request->getHash());
            },
            $this
        );
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function updateConfig(string $hash): void
    {
        $this->updateHash($hash);
        $this->configService->save(self::PARAM_MASTER_PASS_TIME, (string)time());
    }

    /**
     * @inheritDoc
     */
    public function updateHash(string $hash): void
    {
        $this->configService->save(self::PARAM_MASTER_PASS_HASH, $hash);
    }
}
