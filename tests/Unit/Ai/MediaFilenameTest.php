<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Services\MediaFilename;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\Title;
use DateTimeImmutable;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use PHPUnit\Framework\TestCase;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\ValueObjects\Title as PresetTitle;
use Preset\Domain\ValueObjects\Type as PresetType;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

final class MediaFilenameTest extends TestCase
{
    private UserEntity $user;
    private WorkspaceEntity $workspace;

    protected function setUp(): void
    {
        [$this->user, $this->workspace] = Fixtures::userAndWorkspace();
        $this->workspace->setName(new Name('Mon Espace'));
    }

    private function image(?string $title, ?string $prompt = null): ImageEntity
    {
        $image = new ImageEntity($this->workspace, $this->user, new Model('test-image-model'));
        $image->setTitle(new Title($title));
        if ($prompt !== null) {
            $image->setRequestParams(RequestParams::fromArray(['prompt' => $prompt]));
        }
        $image->setOriginalDates(new DateTimeImmutable('2026-11-11 23:30:00'));

        return $image;
    }

    private function file(string $key = 'abc/def.png'): FileEntity
    {
        return new FileEntity(new Storage('local'), new ObjectKey($key), new Url('https://cdn.test/x'), new Size(1));
    }

    private function name(ImageEntity $item, ?int $rank = null, string $key = 'abc/def.png', bool $member = true, bool $folderVisible = true): string
    {
        return MediaFilename::forItem($item, $this->file($key), $rank, $member ? $this->user : null, $folderVisible);
    }

    public function testTheTitleOfAWorkspaceCreationKeepsItsAccents(): void
    {
        self::assertSame(
            'Mon-Espace_Chien-sur-la-plage-à-Noël_2026-11-11.png',
            $this->name($this->image('Chien sur la plage à Noël')),
        );
    }

    public function testTheWorkFolderNamesTheProjectInsteadOfTheWorkspace(): void
    {
        $image = $this->image('Affiche');
        $image->setWorkFolder(new WorkFolderEntity($this->workspace, WorkFolderType::PROJECT, 'Campagne été', $this->user));

        self::assertSame('Campagne-été_Affiche_2026-11-11.png', $this->name($image));
        // A folder its viewer may not open is not named: the workspace stands in.
        self::assertSame('Mon-Espace_Affiche_2026-11-11.png', $this->name($image, folderVisible: false));
        self::assertSame('Mon-Espace_Affiche_2026-11-11.png', MediaFilename::forItem($image, $this->file(), null, $this->user));
    }

    public function testWithoutTitleTheFirstWordsOfThePromptAreUsed(): void
    {
        $image = $this->image(null, 'Un chien sur la plage au coucher du soleil avec des vagues');

        self::assertSame('Mon-Espace_Un-chien-sur-la-plage-au_2026-11-11.png', $this->name($image));
    }

    public function testAWithheldPromptIsNeverUsedAsAName(): void
    {
        $preset = (new PresetEntity(PresetType::IMAGE_GENERATION, new PresetTitle('Secret')))->setLocked(true);
        $image = $this->image('', 'ULTRASECRETRECIPE glossy red');
        $image->setPreset($preset);

        $name = $this->name($image);

        self::assertSame('Mon-Espace_image_2026-11-11.png', $name);
        self::assertStringNotContainsString('ULTRASECRET', $name);
    }

    public function testAnUnlockedTemplateDoesNotHideItsPrompt(): void
    {
        $preset = (new PresetEntity(PresetType::IMAGE_GENERATION, new PresetTitle('Open')))->setLocked(false);
        $image = $this->image('', 'glossy red');
        $image->setPreset($preset);

        self::assertSame('Mon-Espace_glossy-red_2026-11-11.png', $this->name($image));
    }

    public function testNeitherTitleNorPromptGivesAWordForTheKind(): void
    {
        self::assertSame('Mon-Espace_image_2026-11-11.png', $this->name($this->image(null)));

        $video = new VideoEntity($this->workspace, $this->user, new Model('test-video-model'));
        $video->setOriginalDates(new DateTimeImmutable('2026-11-11'));
        self::assertSame(
            'Mon-Espace_video_2026-11-11.mp4',
            MediaFilename::forItem($video, $this->file('a/b.mp4'), null, $this->user),
        );
    }

    public function testTheRankComesFromOneAndIsLeftOutWithoutABatch(): void
    {
        $image = $this->image('Affiche');

        self::assertSame('Mon-Espace_Affiche_2026-11-11_2.png', $this->name($image, 2));
        self::assertSame('Mon-Espace_Affiche_2026-11-11.png', $this->name($image, null));
        self::assertSame('Mon-Espace_Affiche_2026-11-11.png', $this->name($image, 0));
    }

    public function testTheExtensionIsTheFilesOwnThenOneByKind(): void
    {
        $image = $this->image('Affiche');

        self::assertSame('Mon-Espace_Affiche_2026-11-11.jpg', $this->name($image, null, 'k/photo.JPG'));
        self::assertSame('Mon-Espace_Affiche_2026-11-11.png', $this->name($image, null, 'k/noextension'));
        self::assertSame(
            'x_2026-11-11.mp4',
            MediaFilename::build('', 'x', null, new DateTimeImmutable('2026-11-11'), null, '', 'video'),
        );
        self::assertSame(
            'x_2026-11-11.bin',
            MediaFilename::build('', 'x', null, new DateTimeImmutable('2026-11-11'), null, '', 'media'),
        );
    }

    public function testTheProjectIsKeptFromWhoIsNotInTheWorkspace(): void
    {
        $image = $this->image('Affiche');
        [$stranger] = Fixtures::userAndWorkspace();

        self::assertSame('Affiche_2026-11-11.png', $this->name($image, null, 'a/b.png', false));
        self::assertSame(
            'Affiche_2026-11-11.png',
            MediaFilename::forItem($image, $this->file(), null, $stranger),
        );
    }

    public function testForbiddenCharactersAndEmojiAreRemoved(): void
    {
        $image = $this->image("a<b>c:d\"e/f\\g|h?i*j \u{1F600} k\x07l");

        self::assertSame('Mon-Espace_a-b-c-d-e-f-g-h-i-j-k-l_2026-11-11.png', $this->name($image));
    }

    public function testAnInvisibleFormatCharacterSeparatesWordsAndCannotReverseTheName(): void
    {
        // A right-to-left override would show « photo.exe » as « photo.gnp »; a zero-width joiner hides a word break.
        $image = $this->image("photo\u{202E}gnp.exe a\u{200D}b\u{FEFF}c");

        self::assertSame('Mon-Espace_photo-gnp.exe-a-b-c_2026-11-11.png', $this->name($image));
    }

    public function testTheDateIsYearMonthDayAsStored(): void
    {
        $image = $this->image('Affiche');
        $image->setOriginalDates(new DateTimeImmutable('2026-03-07 23:30:00', new \DateTimeZone('UTC')));

        self::assertSame('Mon-Espace_Affiche_2026-03-07.png', $this->name($image));
    }

    public function testDecomposedAccentsAreComposed(): void
    {
        $image = $this->image("e\u{0301}te\u{0301}");

        self::assertSame("Mon-Espace_\u{00E9}t\u{00E9}_2026-11-11.png", $this->name($image));
    }

    public function testATitleMadeOfNothingKeepableFallsBack(): void
    {
        self::assertSame('Mon-Espace_image_2026-11-11.png', $this->name($this->image('...  <>:"/\\|?*  ...')));
    }

    public function testAVeryLongMultiByteTitleIsCutOnACharacterAndKeepsDateRankAndExtension(): void
    {
        // Both parities of the room left, so one of them lands inside a two-byte character.
        foreach (['é', 'aé', 'été à Noël '] as $unit) {
            $name = $this->name($this->image(str_repeat($unit, 200)), 3);

            self::assertLessThanOrEqual(120, strlen($name));
            self::assertTrue(mb_check_encoding($name, 'UTF-8'));
            self::assertMatchesRegularExpression('/^Mon-Espace_[^_]{20,}_2026-11-11_3\.png$/u', $name);
            self::assertSame($name, MediaFilename::safe($name));
        }
    }

    public function testAHugeProjectNameCannotCrowdOutTheRest(): void
    {
        $image = $this->image('Affiche');
        $image->setWorkFolder(new WorkFolderEntity($this->workspace, WorkFolderType::PROJECT, str_repeat('é', 100), $this->user));

        $name = $this->name($image, 2);

        self::assertLessThanOrEqual(120, strlen($name));
        self::assertStringEndsWith('_Affiche_2026-11-11_2.png', $name);
    }

    /** #718: a cover takes the creation's name, « cover » where a rank would be. */
    public function testACoverIsNamedAfterItsCreationWithCoverInTheRanksPlace(): void
    {
        $video = new VideoEntity($this->workspace, $this->user, new Model('test-video-model'));
        $video->setTitle(new Title('Chien'));
        $video->setOriginalDates(new DateTimeImmutable('2026-11-11 08:00:00'));

        self::assertSame('Mon-Espace_Chien_2026-11-11_cover.jpg', MediaFilename::forItem($video, $this->file('a/b.jpg'), null, $this->user, true, true));
        // Never a rank beside it, and an image even without an extension.
        self::assertSame('Mon-Espace_Chien_2026-11-11_cover.jpg', MediaFilename::forItem($video, $this->file('a/b.jpg'), 3, $this->user, true, true));
        self::assertSame('Chien_2026-11-11_cover.png', MediaFilename::build('', 'Chien', null, new DateTimeImmutable('2026-11-11'), null, '', 'video', true));
        // Untitled, the creation's own word stands in.
        self::assertSame('Mon-Espace_video_2026-11-11_cover.png', MediaFilename::build('Mon Espace', '', null, new DateTimeImmutable('2026-11-11'), null, 'png', 'video', true));
        // Not a cover: unchanged.
        self::assertSame('Mon-Espace_Chien_2026-11-11_3.mp4', MediaFilename::forItem($video, $this->file('a/b.mp4'), 3, $this->user, true));
    }

    /** @dataProvider reserved */
    public function testSafeAvoidsReservedWindowsNamesAndTrailingDots(string $in, string $out): void
    {
        self::assertSame($out, MediaFilename::safe($in));
    }

    public static function reserved(): array
    {
        return [
            'CON' => ['CON.mp4', '_CON.mp4'],
            'lower aux' => ['aux', '_aux'],
            'com1' => ['COM1.png', '_COM1.png'],
            'lpt9' => ['lpt9.txt', '_lpt9.txt'],
            'not reserved' => ['console.mp4', 'console.mp4'],
            'trailing dots' => ['abc. .', 'abc'],
            'empty' => ['', 'download'],
            'only forbidden' => ['<>:"', 'download'],
        ];
    }
}
