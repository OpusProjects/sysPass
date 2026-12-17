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

namespace SP\Domain\Crypt;

use SP\Domain\Core\Exceptions\SPException;
use RuntimeException;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Crypt\VaultInterface;
use SP\Domain\Core\Exceptions\CryptException;

/**
 * Class Vault
 *
 * @package SP\Infrastructure\Crypt
 */
final class Vault implements VaultInterface
{
    private ?string $data    = null;
    private ?string $key     = null;
    private int     $timeSet = 0;

    private function __construct(private readonly CryptInterface $crypt)
    {
    }

    public static function factory(CryptInterface $crypt): VaultInterface
    {
        return new self($crypt);
    }

    /**
     * Rebuild a stored vault
     *
     * The ones that sysPass 3 stored, in public links and API tokens, name another class. What they
     * hold is the same and encrypted the same way, so the values are read whatever the class is.
     *
     * @throws SPException
     */
    public static function fromSerialized(string $serialized, CryptInterface $crypt): VaultInterface
    {
        $properties = Serde::deserializeProperties($serialized);

        $vault = new self($crypt);
        $vault->data = $properties['data'] ?? null;
        $vault->key = $properties['key'] ?? null;
        $vault->timeSet = (int)($properties['timeSet'] ?? 0);

        return $vault;
    }

    /**
     * Re-key this vault
     *
     * @throws CryptException
     */
    public function reKey(string $newSeed, string $oldSeed): VaultInterface
    {
        $vault = new Vault($this->crypt);
        $vault->seal($this->getData($oldSeed), $newSeed);
        // Another key for the same data, which is as old as it was.
        $vault->timeSet = $this->timeSet;

        return $vault;
    }

    /**
     * Create a new vault with the saved data
     *
     * @throws CryptException
     */
    public function saveData(string $data, string $key): VaultInterface
    {
        $vault = new Vault($this->crypt);
        $vault->timeSet = time();
        $vault->seal($data, $key);

        return $vault;
    }

    /**
     * Encrypt the data of this vault
     *
     * @throws CryptException
     */
    private function seal(string $data, string $key): void
    {
        $this->key = $this->crypt->makeSecuredKey($key);
        $this->data = $this->crypt->encrypt($data, $this->key, $key);
    }

    /**
     * Get the data decrypted
     *
     * @throws CryptException
     */
    public function getData(string $key): string
    {
        if ($this->data === null || $this->key === null) {
            throw new RuntimeException('Either data or key must be set');
        }

        return $this->crypt->decrypt($this->data, $this->key, $key);
    }

    /**
     * Serialize the current vault
     */
    public function getSerialized(): string
    {
        return Serde::serialize($this);
    }

    /**
     * Get the last time the data was set
     *
     * @return int
     */
    public function getTimeSet(): int
    {
        return $this->timeSet;
    }
}
