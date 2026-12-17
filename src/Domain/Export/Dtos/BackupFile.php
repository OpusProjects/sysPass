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

namespace SP\Domain\Export\Dtos;

use SP\Domain\Common\Dtos\Dto;
use SP\Domain\Core\AppInfoInterface;
use SP\Domain\File\FileSystem;

/**
 * Class BackupFile
 */
final class BackupFile extends Dto
{
    public function __construct(
        private readonly BackupType $backupType,
        private readonly string     $hash,
        private readonly string     $path,
        private readonly string     $extension
    ) {
    }

    public function __toString(): string
    {
        return sprintf(
            '%s_%s-%s.%s',
            FileSystem::buildPath($this->path, AppInfoInterface::APP_NAME),
            $this->backupType->name,
            $this->hash,
            $this->extension
        );
    }

    /**
     * What an archive is called after the hash, and what it was before
     *
     * The archive handler adds `.tar.gz` to the name it is given, which already has an extension.
     */
    private const EXTENSIONS = ['sql.tar.gz', 'tar.tar.gz', 'xml.tar.gz', 'tar.gz', 'gz'];

    /**
     * The archive currently on disk for the given hash, or null when there is none
     */
    public static function existing(BackupType $backupType, ?string $hash, string $path): ?string
    {
        return self::find($backupType, $hash, $path, self::EXTENSIONS);
    }

    /**
     * The export currently on disk for the given hash, or null when there is none
     *
     * The web archives its export once it has verified it; the API leaves the `.xml` it wrote.
     * Both record the same hash, so a download that looked only for the archive answered "no
     * export" after an API export — and a missing file was a 500 naming the server's path.
     */
    public static function existingExport(?string $hash, string $path): ?string
    {
        return self::find(BackupType::export, $hash, $path, [...self::EXTENSIONS, 'xml']);
    }

    /**
     * @param string[] $extensions
     */
    private static function find(BackupType $backupType, ?string $hash, string $path, array $extensions): ?string
    {
        if ($hash === null || $hash === '') {
            return null;
        }

        foreach ($extensions as $extension) {
            $file = (string)new self($backupType, $hash, $path, $extension);

            if (is_file($file)) {
                return $file;
            }
        }

        return null;
    }

    public function withPath(string $path): BackupFile
    {
        return new self($this->backupType, $this->hash, $path, $this->extension);
    }

    public function withHash(string $hash): BackupFile
    {
        return new self($this->backupType, $hash, $this->path, $this->extension);
    }
}
