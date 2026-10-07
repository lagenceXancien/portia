<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\AccessControls\SourceAccessControl;
use Presentation\AccessControls\StoredFileAccessControl;

/**
 * C2-05: an object without a file record is refused unless it is a site
 * asset, an image at the root of the storage. Before this correction every
 * object without a record was public, except two prefixes.
 */
final class SiteAssetAllowlistTest extends TestCase
{
    /** @dataProvider siteAssets */
    public function testASiteAssetIsPublic(string $key): void
    {
        self::assertTrue($this->access()->isSiteAsset($key), $key);
    }

    /** @return iterable<string, array{string}> */
    public static function siteAssets(): iterable
    {
        yield 'logo' => ['0192f3a4-7c1e-7b8a-9d2e-5f6a7b8c9d0e.png'];
        yield 'leading slash' => ['/0192f3a4-7c1e-7b8a-9d2e-5f6a7b8c9d0e.webp'];
        yield 'jpeg in capitals' => ['cover.JPEG'];
        yield 'icon' => ['favicon.ico'];
        yield 'svg' => ['logo.svg'];
    }

    /** @dataProvider orphanObjects */
    public function testAnyOtherObjectWithoutRecordIsRefused(string $key): void
    {
        self::assertFalse($this->access()->isSiteAsset($key), $key);
    }

    /** @return iterable<string, array{string}> */
    public static function orphanObjects(): iterable
    {
        yield 'provider input' => ['provider-input/luma/entree.png'];
        yield 'storage probe' => ['.storage-check/readiness'];
        yield 'image in a workspace directory' => ['workspace-1/user-2/photo.png'];
        yield 'document at the root' => ['rapport.pdf'];
        yield 'archive at the root' => ['export.zip'];
        yield 'html at the root' => ['page.html'];
        yield 'hidden file' => ['.env.png'];
        yield 'empty' => [''];
        yield 'directory only' => ['uploads/'];
        yield 'very long name' => [str_repeat('a', 200) . '.png'];
    }

    private function access(): StoredFileAccessControl
    {
        return new StoredFileAccessControl(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(LibraryItemAccessControl::class),
            $this->createStub(SourceAccessControl::class),
            $this->createStub(PresetAccessControl::class),
        );
    }
}
