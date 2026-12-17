<?php

declare(strict_types=1);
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

namespace SP\Tests\Integration\Domain\Upgrade;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Infrastructure\Database\MysqlFileParser;
use SP\Infrastructure\File\FileHandler;

use function SP\Tests\getDbHandler;

/**
 * A database that came from sysPass 3 ends up storing what a fresh one does.
 *
 * The schema of a fresh installation was corrected in place, with no migration, so an upgraded one
 * kept refusing an emoji in a name and the deletion of a custom field in use.
 *
 * The real files run against a real server, on the fresh schema put back to how sysPass 3 left it.
 */
#[Group('integration')]
final class UpgradedDatabaseMatchesTest extends TestCase
{
    private const SCHEMA = 'syspass_upgraded_probe';
    /**
     * Tied to each other by the plugin's name, so the database refuses to convert either
     */
    private const NOT_CONVERTED = ['Plugin', 'PluginData'];

    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pdo = getDbHandler()->getConnection();

        // A scratch schema: the fixture database belongs to every other test in the run
        $this->pdo->exec(sprintf('DROP DATABASE IF EXISTS `%s`', self::SCHEMA));
        $this->pdo->exec(sprintf('CREATE DATABASE `%s`', self::SCHEMA));
        $this->pdo->exec(sprintf('USE `%s`', self::SCHEMA));

        $this->execute('dbstructure', ';');

        foreach ($this->tables() as $table) {
            $this->pdo->exec(
                sprintf('ALTER TABLE `%s` CONVERT TO CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci', $table)
            );
        }

        $this->pdo->exec('ALTER TABLE `EventLog` MODIFY COLUMN `login` varchar(25) DEFAULT NULL');

        // The key as sysPass 3 had it, whatever the fresh schema calls its own
        $this->pdo->exec(
            sprintf('ALTER TABLE `CustomFieldData` DROP FOREIGN KEY `%s`', $this->definitionKey()['CONSTRAINT_NAME'])
        );
        $this->pdo->exec(
            'ALTER TABLE `CustomFieldData` ADD CONSTRAINT `fk_CustomFieldData_definitionId`
                FOREIGN KEY (`definitionId`) REFERENCES `CustomFieldDefinition` (`id`)'
        );
    }

    protected function tearDown(): void
    {
        $this->pdo->exec(sprintf('DROP DATABASE IF EXISTS `%s`', self::SCHEMA));

        parent::tearDown();
    }

    /**
     * Every table holds any character. Run twice, as an interrupted upgrade runs it again.
     */
    #[Test]
    public function everyTableStoresEveryCharacter(): void
    {
        $this->execute('40026121701', '$$');
        $this->execute('40026121701', '$$');

        $left = $this->pdo->query(
            "SELECT DISTINCT c.TABLE_NAME FROM information_schema.COLUMNS c
                INNER JOIN information_schema.TABLES t
                    ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
                WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE'
                    AND c.CHARACTER_SET_NAME IN ('utf8', 'utf8mb3')"
        )->fetchAll(PDO::FETCH_COLUMN);

        self::assertSame([], array_values(array_diff($left, self::NOT_CONVERTED)));
    }

    /**
     * The event log holds the longest login a user can have.
     */
    #[Test]
    public function theEventLogHoldsAWholeLogin(): void
    {
        $this->execute('40026121701', '$$');

        $login = str_repeat('a', 50);

        $this->pdo->exec(
            "INSERT INTO `EventLog` (`date`, `login`, `ipAddress`, `action`, `level`)
                VALUES (0, '$login', '', 'a', 'INFO')"
        );

        self::assertSame($login, $this->pdo->query('SELECT `login` FROM `EventLog`')->fetchColumn());
    }

    /**
     * Deleting a custom field is no longer refused because an item has a value for it.
     */
    #[Test]
    public function aCustomFieldInUseCanBeDeleted(): void
    {
        $this->execute('40026121702', '$$');

        self::assertSame('CASCADE', $this->definitionKey()['DELETE_RULE']);
    }

    /**
     * The links that deleted accounts left behind go, and the others stay.
     */
    #[Test]
    public function theLinksOfDeletedAccountsAreRemoved(): void
    {
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $this->pdo->exec(
            "INSERT INTO `Account` (`id`, `userGroupId`, `userId`, `userEditId`, `clientId`, `categoryId`, `name`, `pass`, `key`, `dateAdd`)
                VALUES (7, 1, 1, 1, 1, 1, 'a', '', '', NOW())"
        );
        $this->pdo->exec(
            "INSERT INTO `PublicLink` (`itemId`, `hash`, `userId`, `typeId`, `dateAdd`, `dateExpire`)
                VALUES (7, 'a', 1, 1, 0, 0), (8, 'b', 1, 1, 0, 0)"
        );
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        $this->execute('40026121703', '$$');

        self::assertEquals([7], $this->pdo->query('SELECT `itemId` FROM `PublicLink`')->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Runs a schema file the way the installer and the upgrade do.
     */
    private function execute(string $file, string $delimiter): void
    {
        $path = sprintf('%s/schemas/%s.sql', REAL_APP_ROOT, $file);

        foreach ((new MysqlFileParser(new FileHandler($path)))->parse($delimiter) as $query) {
            $this->pdo->exec($query);
        }
    }

    /**
     * @return string[]
     */
    private function tables(): array
    {
        $tables = $this->pdo->query(
            "SELECT TABLE_NAME FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
        )->fetchAll(PDO::FETCH_COLUMN);

        // The two-factor tables did not exist in sysPass 3, and were created as they are now
        return array_diff($tables, self::NOT_CONVERTED, ['UserTotp', 'UserTotpRecovery']);
    }

    /**
     * The key that ties a custom field's values to its definition.
     *
     * @return array<string, string>
     */
    private function definitionKey(): array
    {
        return $this->pdo->query(
            "SELECT CONSTRAINT_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
                WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'CustomFieldData'"
        )->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * The presets get the same hash that saving them gives.
     */
    #[Test]
    public function theHashesOfThePresetsAreWrittenAgain(): void
    {
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $this->pdo->exec(
            "INSERT INTO `ItemPreset` (`type`, `userProfileId`, `fixed`, `priority`, `data`, `hash`)
                VALUES ('a', 1, 0, 10, '', SHA1('a00110'))"
        );
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        $this->execute('40026121704', '$$');

        self::assertSame(
            sha1('a|0|0|1|10'),
            $this->pdo->query('SELECT `hash` FROM `ItemPreset`')->fetchColumn()
        );
    }
}
