<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use AgentWork\Application\MissionUploads;
use Laminas\Diactoros\Stream;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\Uploads\UploadKind;
use Shared\Infrastructure\Uploads\UploadPolicy;
use Shared\Infrastructure\Uploads\UploadValidationException;
use Shared\Infrastructure\Uploads\ValidatedUpload;
use ZipArchive;

final class UploadPolicyTest extends TestCase
{
    public function testAcceptsPlainTextSourceUsingDetectedMime(): void
    {
        $upload = (new UploadPolicy())->validate(
            $this->upload('notes.txt', 'hello world'),
            UploadKind::SOURCE,
        );

        self::assertSame('txt', $upload->extension);
        self::assertSame('text/plain', $upload->mimeType);
        self::assertSame(11, $upload->size);
    }

    /** @dataProvider rejectedFiles */
    public function testRejectsDangerousOrMismatchedFiles(
        string $filename,
        string $contents,
    ): void {
        $this->expectException(UploadValidationException::class);

        (new UploadPolicy())->validate(
            $this->upload($filename, $contents),
            UploadKind::SOURCE,
        );
    }

    /** @return iterable<string,array{string,string}> */
    public static function rejectedFiles(): iterable
    {
        yield 'svg' => ['icon.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'];
        yield 'html' => ['payload.html', '<script>alert(1)</script>'];
        yield 'executable' => ['payload.exe', "MZ\x90\x00"];
        yield 'fake pdf' => ['report.pdf', 'not a pdf'];
    }

    /** @dataProvider officeFiles */
    public function testTheChatTakesTheOfficeFilesAnAgentOpensWhenTheyAreWhatTheirNameSays(
        string $extension,
        string $part,
        string $content,
    ): void {
        $archive = (string) tempnam(sys_get_temp_dir(), 'office');
        $zip = new ZipArchive();
        $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString($part, $content);
        $zip->close();
        $bytes = (string) file_get_contents($archive);
        unlink($archive);

        $policy = new UploadPolicy();
        $taken = $policy->validate($this->upload('ventes.' . $extension, $bytes), UploadKind::CHAT);
        self::assertSame($extension, $taken->extension);

        $this->expectException(UploadValidationException::class);
        $policy->validate($this->upload('ventes.docx', $bytes), UploadKind::CHAT);
    }

    /** @return iterable<string,array{string,string,string}> */
    public static function officeFiles(): iterable
    {
        yield 'Excel' => ['xlsx', 'xl/workbook.xml', '<workbook/>'];
        yield 'PowerPoint' => ['pptx', 'ppt/presentation.xml', '<presentation/>'];
        yield 'OpenDocument' => ['ods', 'mimetype', 'application/vnd.oasis.opendocument.spreadsheet'];
    }

    /** The composer offers an Agent what both doors accept: with the first message, and while it works. */
    public function testThePageOffersAnAgentOnlyWhatTheServerAccepts(): void
    {
        $page = (string) file_get_contents(__DIR__ . '/../../../resources/assets/js/app/chat.js');
        self::assertSame(1, preg_match('/AGENT_TYPES = \[(.*?)\];/s', $page, $list));
        preg_match_all("/'(?:\.|image\/)([a-z]+)'/", $list[1], $offered);
        self::assertContains('xlsx', $offered[1]);
        self::assertSame([], array_diff($offered[1], MissionUploads::FORMATS));
    }

    public function testRejectsDeclaredFileLargerThanPolicyBeforeReading(): void
    {
        $file = $this->upload(
            'notes.txt',
            'small',
            UploadPolicy::SOURCE_MAX_BYTES + 1,
        );

        $this->expectException(UploadValidationException::class);
        (new UploadPolicy())->validate($file, UploadKind::SOURCE);
    }

    public function testEnforcesChatCountAndCombinedSize(): void
    {
        $policy = new UploadPolicy();
        $small = new ValidatedUpload('x', 'a.txt', 'txt', 'text/plain', 1);

        try {
            $policy->assertChatCollection(array_fill(0, 11, $small));
            self::fail('Expected the chat file-count limit to be enforced.');
        } catch (UploadValidationException) {
            self::assertTrue(true);
        }

        $large = new ValidatedUpload(
            '',
            'large.txt',
            'txt',
            'text/plain',
            UploadPolicy::CHAT_MAX_TOTAL_BYTES,
        );
        $this->expectException(UploadValidationException::class);
        $policy->assertChatCollection([$large, $small]);
    }

    public function testChatAcceptsTheRecordingsItsTranscriptionToolReads(): void
    {
        $wav = 'RIFF' . pack('V', 36) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8)
            . 'data' . pack('V', 0);

        $upload = (new UploadPolicy())->validate(
            $this->upload('interview.wav', $wav),
            UploadKind::CHAT,
        );
        self::assertSame('wav', $upload->extension);

        // Ogg is a meeting format, not one the chat's tool hands to the provider.
        $this->expectException(UploadValidationException::class);
        (new UploadPolicy())->validate(
            $this->upload('interview.ogg', 'OggS' . str_repeat("\0", 60)),
            UploadKind::CHAT,
        );
    }

    private function upload(
        string $filename,
        string $contents,
        ?int $declaredSize = null,
    ): UploadedFileInterface {
        $stream = new Stream('php://temp', 'wb+');
        $stream->write($contents);
        $stream->rewind();

        $file = $this->createMock(UploadedFileInterface::class);
        $file->method('getError')->willReturn(UPLOAD_ERR_OK);
        $file->method('getClientFilename')->willReturn($filename);
        $file->method('getSize')->willReturn($declaredSize ?? strlen($contents));
        $file->method('getStream')->willReturn($stream);

        return $file;
    }
}
