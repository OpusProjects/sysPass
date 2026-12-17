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

namespace SP\Application\Export\Services;

use DOMDocument;
use DOMElement;
use SP\Application\Application;
use SP\Domain\Common\Services\Service;
use SP\Application\Export\Ports\XmlExportEntityService;

/**
 * Class XmlExportEntityBase
 */
abstract class XmlExportEntityBase extends Service implements XmlExportEntityService
{
    protected readonly DOMDocument $document;

    public function __construct(
        Application $application
    ) {
        parent::__construct($application);

        $this->document = new DOMDocument('1.0', 'UTF-8');
    }

    /**
     * Create an element whose text content is stored as a proper text node,
     * so special characters such as '&' are correctly escaped on serialization.
     *
     * The characters XML has no way to write are left out. One of them, pasted into the notes of an
     * account, made a file that could not be read back and so no export at all.
     */
    protected function createTextElement(string $tag, string $value): DOMElement
    {
        $value = preg_replace(
            '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u',
            '',
            mb_scrub($value, 'UTF-8')
        ) ?? '';

        $el = $this->document->createElement($tag);
        $el->appendChild($this->document->createTextNode($value));
        return $el;
    }
}
