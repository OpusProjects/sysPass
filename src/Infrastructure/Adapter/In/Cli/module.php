<?php
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2023, Rubén Domínguez nuxsmin@$syspass.org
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

use SP\Domain\Core\Bootstrap\ModuleInterface;
use SP\Infrastructure\Adapter\In\Cli\Init;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;

use function DI\autowire;
use function DI\create;

return [
    // The core LoggerInterface definition already streams to Path::LOG_FILE;
    // the previous override here injected a bare Monolog\Logger, which the
    // container cannot construct ($name has no value)
    Application::class => create(Application::class),
    // With colours only where they are seen: told to use them always, it wrote their codes into
    // the files and the programs that the output was sent to
    OutputInterface::class => create(ConsoleOutput::class),
    InputInterface::class => create(ArgvInput::class),
    ModuleInterface::class => autowire(Init::class)
];
