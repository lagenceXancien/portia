<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\DocumentReader;

use Ai\Infrastructure\Exceptions\UnreadableDocumentException;
use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use Psr\Container\ContainerInterface;
use Throwable;

class DocumentReader
{
    /** @var array<class-string<DocumentReaderInterface>|DocumentReaderInterface> */
    private array $readers = [
        Readers\PdfDocumentReader::class,
        Readers\WordDocumentReader::class,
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
