<?php

declare(strict_types=1);

namespace SP\Tests\Integration\Infrastructure\Adapter\In\Web\Controllers\Account;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Tests\Support\IntegrationTestCase;

/**
 * Class NewAccountExpiryTest
 */
#[Group('integration')]
class NewAccountExpiryTest extends IntegrationTestCase
{
    private const EXPIRE_TIME = 400 * 86400;

    /**
     * The date proposed for the password of a new account was always 90 days away, whatever the
     * time set in the configuration.
     */
    #[Test]
    public function theDateProposedIsTheConfiguredOne(): void
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/create'])
        );

        // The day may change while this runs
        $this->expectOutputRegex(
            sprintf(
                '/value="(%s|%s)"/',
                date('Y-m-d', time() + self::EXPIRE_TIME),
                date('Y-m-d', time() + self::EXPIRE_TIME + 60)
            )
        );

        IntegrationTestCase::runApp($container);
    }

    protected function getConfigData(): array
    {
        return [
            'isAccountExpireEnabled' => true,
            'getAccountExpireTime' => self::EXPIRE_TIME,
        ] + parent::getConfigData();
    }
}
