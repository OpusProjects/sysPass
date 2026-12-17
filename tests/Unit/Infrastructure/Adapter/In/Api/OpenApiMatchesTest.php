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

namespace SP\Tests\Unit\Infrastructure\Adapter\In\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The published description of the API asks for what the controllers read.
 *
 * Nothing generates `openapi.json`, so a parameter added to a controller, or made required in it,
 * has to be written there too. A client made from the description was refused for leaving out a
 * parameter the description did not mention.
 */
#[Group('unitary')]
class OpenApiMatchesTest extends TestCase
{
    private const CONTROLLERS = REAL_APP_ROOT . '/src/Infrastructure/Adapter/In/Api/Controllers/';

    /**
     * Every operation, with the controller its name says
     *
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function operationProvider(): array
    {
        $spec = json_decode((string)file_get_contents(REAL_APP_ROOT . '/public/api/openapi.json'), true);
        $cases = [];

        foreach (self::routes() as [$method, $path, $controller, $action]) {
            $cases["$method $path"] = [
                $spec['paths'][$path][strtolower($method)] ?? [],
                sprintf('%s%s/%sController.php', self::CONTROLLERS, ucfirst($controller), ucfirst($action)),
            ];
        }

        return $cases;
    }

    /**
     * @param array<string, mixed> $operation
     */
    #[Test]
    #[DataProvider('operationProvider')]
    public function theParametersAreTheOnesTheControllerReads(array $operation, string $controller): void
    {
        self::assertNotEmpty($operation, 'The endpoint is not in the description');

        [$read, $required] = self::readBy((string)file_get_contents($controller));
        [$described, $describedRequired] = self::describedIn($operation);

        self::assertSame($read, $described);
        self::assertSame($required, $describedRequired);
    }

    /**
     * @return array<int, array{string, string, string, string}>
     */
    private static function routes(): array
    {
        preg_match_all(
            "~\['([A-Z]+)',\s*'(/api/v1/[^']+)',\s*'(\w+)',\s*'(\w+)'\]~",
            (string)file_get_contents(REAL_APP_ROOT . '/src/Infrastructure/Adapter/In/Api/Bootstrap.php'),
            $matches,
            PREG_SET_ORDER
        );

        return array_map(static fn(array $match) => array_slice($match, 1), $matches);
    }

    /**
     * @return array{string[], string[]}
     */
    private static function readBy(string $source): array
    {
        preg_match_all("/getParam\w*\(\s*'(\w+)'(\s*,\s*true)?/", $source, $matches, PREG_SET_ORDER);

        $read = $required = [];

        foreach ($matches as $match) {
            $read[] = $match[1];
            isset($match[2]) && $required[] = $match[1];
        }

        return [self::sorted($read), self::sorted($required)];
    }

    /**
     * @param array<string, mixed> $operation
     * @return array{string[], string[]}
     */
    private static function describedIn(array $operation): array
    {
        $body = $operation['requestBody']['content']['application/json']['schema'] ?? [];
        $read = array_keys($body['properties'] ?? []);
        $required = $body['required'] ?? [];

        foreach ($operation['parameters'] ?? [] as $parameter) {
            $name = rtrim($parameter['name'], '[]');
            $read[] = $name;
            ($parameter['required'] ?? false) && $required[] = $name;
        }

        return [self::sorted($read), self::sorted($required)];
    }

    /**
     * Sorted, and without the token's password, which is read before the controller runs. The
     * identifier in the path is left out too, as not every controller needs the account of a file.
     *
     * @param string[] $names
     * @return string[]
     */
    private static function sorted(array $names): array
    {
        $names = array_diff(array_unique($names), ['tokenPass', 'id']);
        sort($names);

        return $names;
    }
}
