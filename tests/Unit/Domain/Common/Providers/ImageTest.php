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

namespace SP\Tests\Unit\Domain\Common\Providers;

use GdImage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\TestCase;
use SP\Domain\Core\Bootstrap\PathsContext;
use SP\Domain\Common\Providers\Image;
use SP\Domain\Core\Exceptions\InvalidImageException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Tests\Support\PHPUnitHelper;
use SP\Tests\Support\Stubs\PhpExtensionCheckerStub;

/**
 * Class ImageTest
 */
#[Group('unitary')]
class ImageTest extends TestCase
{
    use PHPUnitHelper;

    private Image        $imageUtil;
    private PathsContext $pathsContext;

    /**
     * @throws InvalidImageException
     * @throws SPException
     */
    public function testCreateThumbnail()
    {
        $image = 'iVBORw0KGgoAAAANSUhEUgAAABwAAAASCAMAAAB/2U7WAAAABl'
                 . 'BMVEUAAAD///+l2Z/dAAAASUlEQVR4XqWQUQoAIAxC2/0vXZDr'
                 . 'EX4IJTRkb7lobNUStXsB0jIXIAMSsQnWlsV+wULF4Avk9fLq2r'
                 . '8a5HSE35Q3eO2XP1A1wQkZSgETvDtKdQAAAABJRU5ErkJggg==';

        $out = $this->imageUtil->createThumbnail(base64_decode($image));

        $this->assertTrue(imagecreatefromstring(base64_decode($out)) instanceof GdImage);
    }

    /**
     * @throws InvalidImageException
     * @throws SPException
     */
    public function testCreateThumbnailWithException()
    {
        $this->expectException(InvalidImageException::class);
        $this->expectExceptionMessage('Invalid image');

        $this->imageUtil->createThumbnail('');
    }

    /**
     * A very wide, very short image — a banner strip, a signature, a spacer — is an ordinary thing
     * to attach to an account, and scaling it to the thumbnail's width leaves it less than a pixel
     * tall.
     *
     * Regression: the height was floored to zero and handed to imagecreatetruecolor(), which raises
     * a ValueError for that rather than returning false, so it escaped the class as an unhandled
     * error instead of the exception the method documents. Attaching such an image to an account
     * failed with an internal error.
     *
     * @throws InvalidImageException
     * @throws SPException
     */
    public function testCreateThumbnailOfAVeryShortImage()
    {
        $source = imagecreatetruecolor(200, 1);

        ob_start();
        imagepng($source);
        $bytes = (string)ob_get_clean();

        $thumbnail = imagecreatefromstring(base64_decode($this->imageUtil->createThumbnail($bytes)));

        $this->assertInstanceOf(GdImage::class, $thumbnail);
        $this->assertSame(1, imagesy($thumbnail), 'a thumbnail is at least one pixel tall');
    }

    /**
     * A source image can decode fine yet still be unusable: an extreme aspect ratio
     * (e.g. a 1px-wide banner thousands of pixels tall) scales up to a destination canvas
     * so large that GD itself refuses to allocate it. createThumbnail() must turn that GD
     * failure into the documented "Unable to create image" error instead of letting it
     * escape unhandled, or an unusual-but-decodable upload would crash the request instead
     * of failing gracefully.
     *
     * @throws InvalidImageException
     * @throws SPException
     */
    public function testCreateThumbnailWithAnExtremeAspectRatioReportsAnError(): void
    {
        // 1px wide, 950,000px tall: scaled to the fixed 48px thumbnail width, the
        // destination canvas overflows GD's ~2^31 pixel-count ceiling. The height is kept
        // just under libpng's own ~1,000,000px per-axis limit so the fixture itself can
        // still be encoded and decoded.
        $source = imagecreatetruecolor(1, 950000);
        ob_start();
        imagepng($source);
        $image = ob_get_clean();

        $this->expectException(SPException::class);
        $this->expectExceptionMessage('Unable to create image');

        // GD reports the allocation failure with a PHP warning (not an exception), and the
        // production call site does not suppress it; silence it here so the assertion is on
        // the resulting SPException rather than on that expected warning.
        @$this->imageUtil->createThumbnail($image);
    }

    public function testConvertText()
    {
        $out = $this->imageUtil->convertText('test');

        $this->assertTrue(imagecreatefromstring(base64_decode($out)) instanceof GdImage);
    }

    /**
     * convertText()'s canvas width is proportional to the text length, so a caller that
     * hands it an unexpectedly huge string can overflow GD's pixel-count limit the same way
     * an extreme image does in createThumbnail(). Unlike createThumbnail(), convertText()
     * declares no thrown exceptions and must degrade to `false` instead, since callers (e.g.
     * building an account's fallback avatar) rely on a falsy result rather than a catch.
     */
    public function testConvertTextReturnsFalseWhenTheCanvasCannotBeAllocated(): void
    {
        // width = strlen($text) * 10 against a fixed 30px height: long enough to push the
        // canvas past GD's pixel-count ceiling.
        $text = str_repeat('a', 10_000_000);

        $this->assertFalse($this->imageUtil->convertText($text));
    }

    /**
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->getPathsContext();

        $phpExtensionCheckerService = $this->createMock(PhpExtensionCheckerStub::class);
        $phpExtensionCheckerService->expects($this->once())
                                   ->method('checkGd')
                                   ->with(true);

        $this->imageUtil = new Image(
            $phpExtensionCheckerService,
            REAL_APP_ROOT . '/public/vendor/fonts/NotoSans-Regular-webfont.ttf',
            // A real filesystem dir: Image::createPngImage() uses tempnam(), which
            // can't write to the vfsStream-backed Path::TMP and would otherwise fall
            // back to the system temp dir (emitting a PHP notice).
            sys_get_temp_dir()
        );
    }

    /**
     * An account's login is optional, and viewing a password as an image converts the login too.
     */
    public function testConvertTextOfAnEmptyTextIsStillAnImage(): void
    {
        $out = $this->imageUtil->convertText('');

        $this->assertIsString($out);
        $this->assertInstanceOf(GdImage::class, imagecreatefromstring(base64_decode($out)));
    }
}
