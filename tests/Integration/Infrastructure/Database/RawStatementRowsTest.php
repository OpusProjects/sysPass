<?php

declare(strict_types=1);

namespace SP\Tests\Integration\Infrastructure\Database;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Infrastructure\Database\Database;
use SP\Infrastructure\Database\QueryDataFactory;

use function SP\Tests\getDbHandler;

/**
 * The rows of a statement that is not built as a SELECT, on a real server
 */
#[Group('integration')]
final class RawStatementRowsTest extends TestCase
{
    /**
     * The backup asks for the definition of each table this way. It got nothing, and wrote a file
     * that could not be restored.
     */
    #[Test]
    public function theDefinitionOfATableIsRead(): void
    {
        $database = new Database(getDbHandler(), self::createStub(EventDispatcherInterface::class));

        $row = $database
            ->runQuery((new QueryDataFactory())->fromRawSql('SHOW CREATE TABLE Account'))
            ->getData(Simple::class);

        self::assertStringStartsWith('CREATE TABLE `Account`', $row->{'Create Table'});
    }
}
