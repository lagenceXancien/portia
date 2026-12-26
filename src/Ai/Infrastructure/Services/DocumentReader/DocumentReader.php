<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\DocumentReader;

use Ai\Infrastructure\Exceptions\UnreadableDocumentException;
use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use Psr\Container\ContainerInterface;
use Throwable;

class DocumentReader
{
    /** The files that have words to show; a picture or an archive has none here. */
    private const WITH_WORDS = [
        'doc', 'docx', 'odt', 'pdf', 'pptx', 'xlsx', 'ods', 'csv', 'txt', 'md', 'html', 'json', 'xml',
    ];

    /** @var array<class-string<DocumentReaderInterface>|DocumentReaderInterface> */
    private array $readers = [
        Readers\PdfDocumentReader::class,
        Readers\WordDocumentReader::class,
        Readers\SpreadsheetDocumentReader::class,
        Readers\PresentationDocumentReader::class,
        Readers\HtmlDocumentReader::class,
        Readers\XmlDocumentReader::class,
        Readers\JsonDocumentReader::class,
        Readers\YamlDocumentReader::class,
        Readers\CsvDocumentReader::class,
        Readers\PlainTextDocumentReader::class,
    ];

    public function __construct(
        private readonly PublicHttpFetcher $fetcher,
        private readonly ContainerInterface $container,
    ) {
    }

    /**
     * @param class-string<DocumentReaderInterface>|DocumentReaderInterface $reader
     * @return void
     */
    public function addReader(string|DocumentReaderInterface $reader): void
    {
        $this->readers[] = $reader;
    }

    /** What a file says, '' when it cannot be read: the file itself is what counts. */
    public function words(string $contents, string $extension, int $max): string
    {
        $extension = strtolower($extension);
        if (!in_array($extension, self::WITH_WORDS, true)) {
            return '';
        }
        try {
            $words = (string) $this->read($contents, $extension === 'md' ? 'txt' : $extension, $max);
        } catch (Throwable) {
            return '';
        }

        return mb_check_encoding($words, 'UTF-8') ? trim($words) : '';
    }

    public function readFromUrl(string $url, ?int $max = null): ?string
    {
        $response = $this->fetcher->fetch($url);
        return $this->read($response->body, $response->contentType, $max);
    }

    /**
     * @param null|string $ext extension without dot or mime
     */
    public function read(
        string $contents,
        ?string $ext = null,
        ?int $max = null
    ): ?string {
        if ($max !== null && $max < 0) {
            $max = null;
        }

        $identifier = $ext;
        if (!$ext) {
            $identifier = trim($contents);
        }

        foreach ($this->readers as $index => $reader) {
            if (!($reader instanceof DocumentReaderInterface)) {
                try {
                    /** @var DocumentReaderInterface */
                    $reader = $this->container->get($reader);
                    $this->readers[$index] = $reader;
                } catch (Throwable $th) {
                    unset($this->readers[$index]);
                    continue;
                }
            }

            if ($reader->supports($identifier)) {
                try {
                    return $reader->read($contents, $max);
                } catch (UnreadableDocumentException) {
                    continue;
                }
            }
        }

        // If no reader could handle the content, return null
        return null;
    }
}
