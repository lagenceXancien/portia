<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\MessageEntity;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Override;
use Shared\Infrastructure\Documents\SimpleDocumentGenerator;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class GenerateDocument extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'generate_document';

    public function __construct(
        private CdnInterface $cdn,
        private SimpleDocumentGenerator $generator,

        #[Inject('option.features.tools.generate_document.is_enabled')]
        private ?bool $isEnabled = true,
    ) {}

    #[Override]
    public function isEnabled(): bool
    {
        return $this->isEnabled !== false;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Generates downloadable structured files on the server and attaches them to the assistant message. Supported formats: HTML, Markdown, CSV, JSON, XML, DOCX and XLSX. Use this when the user explicitly wants one of those formats, an editable Word document, or an Excel spreadsheet. Always provide the final file contents, not a summary.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'format' => [
                    'type' => 'string',
                    'enum' => ['html', 'markdown', 'csv', 'json', 'xml', 'docx', 'xlsx'],
                    'description' => 'The output file format.',
                ],
                'title' => [
                    'type' => 'string',
                    'description' => 'Document title used for the filename and, when relevant, as a heading.',
                ],
                'filename' => [
                    'type' => 'string',
                    'description' => 'Optional filename requested by the user. The correct extension will be enforced automatically.',
                ],
                'content' => [
                    'type' => 'string',
                    'description' => 'The complete final file contents. For JSON and XML, return valid syntax only, without markdown fences or explanations. For XLSX, this can be CSV-like text or a JSON array when sheets is not provided.',
                ],
                'sheets' => [
                    'type' => 'array',
                    'description' => 'Optional structured spreadsheet data for XLSX generation. Prefer this for multi-sheet or table-heavy spreadsheets. Put headers in the first row.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'name' => [
                                'type' => 'string',
                                'description' => 'Sheet name.',
                            ],
                            'rows' => [
                                'type' => 'array',
                                'description' => 'Table rows for the sheet. Each nested array is one row.',
                                'items' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'string',
                                    ],
                                ],
                            ],
                        ],
                        'required' => ['rows'],
                    ],
                ],
            ],
            'required' => ['format'],
        ];
    }

    #[Override]
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string
    {
        return 'Call generate_document only when the user explicitly wants a downloadable HTML, Markdown, CSV, JSON, XML, DOCX, or XLSX file, or clearly wants an editable Word document or an Excel spreadsheet. Use DOCX for editable text deliverables such as proposals, letters, contracts, reports, or templates the user may modify later. Use XLSX for tables, lead lists, budgets, scorecards, datasets, reports with rows and columns, or multi-sheet spreadsheets. Use HTML for web pages or email templates. Use Markdown for documentation or README-style content. Use CSV for simple flat table exports. Use JSON or XML for machine-readable structured data. If the user explicitly asks for PDF, do not use this tool. Do not generate multiple file formats unless the user asks for them. Pass the final file contents only. For JSON and XML, return valid syntax without markdown fences or commentary. For XLSX, prefer using sheets with headers in the first row when the output is tabular or multi-sheet. After the file is generated, tell the user that it is attached to the message and ready to download. When a work folder is selected, the file is also saved in that folder: use this tool rather than handing the task to an agent. When no work folder is selected and the user wants the file saved or filed in a folder or client folder, never say it is impossible: generate the file now if they asked for it, then tell them that to save it in a folder they pick that folder in the "+" menu of the message box, under "Work context" (in French: "Contexte de travail"), and ask again; it applies from their next message.';
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        $format = trim((string) ($params['format'] ?? ''));
        $content = trim((string) ($params['content'] ?? ''));

        if ($format === '') {
            throw new CallException('Missing parameter: format');
        }

        if ($content === '' && !is_array($params['sheets'] ?? null)) {
            throw new CallException('Missing parameter: content');
        }

        $title = trim((string) ($params['title'] ?? ''));
        $filename = trim((string) ($params['filename'] ?? ''));
        $sheets = is_array($params['sheets'] ?? null) ? $params['sheets'] : null;

        try {
            $document = $this->generator->generate($format, $title, $content, $sheets);
        } catch (\Throwable $th) {
            throw new CallException($th->getMessage(), previous: $th);
        }

        $normalizedFormat = $this->generator->normalizeFormat($format);

        if ($title === '') {
            $title = $this->defaultTitle($normalizedFormat);
        }

        $name = $this->buildObjectKey(
            $document['extension'],
            $title,
            $filename,
            $workspace,
            $user
        );

        try {
            $this->cdn->write('/' . $name, $document['content']);
        } catch (\Throwable $th) {
            throw new CallException('Unable to generate the document file.', previous: $th);
        }

        $file = new FileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($name),
            new Url($this->cdn->getUrl($name)),
            new Size(strlen($document['content']))
        );
        $file->markAsVectorized();
        // Le fil affiche ce nom ; sans lui la carte disait « File ».
        $file->addMeta('name', ($filename !== '' ? pathinfo($filename, PATHINFO_FILENAME) : $title) . '.' . $document['extension']);

        return new CallResponse(
            sprintf(
                '%s file "%s" generated successfully. Tell the user that the file is attached to this message.' . $this->folderNote($conversation),
                strtoupper($document['extension']),
                $title
            ),
            new CreditCount(0),
            file: $file
        );
    }

    private function defaultTitle(string $format): string
    {
        return match ($format) {
            'html' => 'Generated HTML document',
            'markdown' => 'Generated Markdown document',
            'csv' => 'Generated CSV export',
            'json' => 'Generated JSON document',
            'xml' => 'Generated XML document',
            'docx' => 'Generated DOCX document',
            'xlsx' => 'Generated XLSX workbook',
            default => 'Generated document',
        };
    }

    private function buildObjectKey(
        string $extension,
        string $title,
        string $filename,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): string {
        $path = $this->cdn->generatePath($extension, $workspace, $user);
        $directory = dirname($path);
        $directory = $directory === '.' ? '' : trim($directory, '/');
        $suffix = pathinfo($path, PATHINFO_FILENAME);

        $base = $filename !== ''
            ? pathinfo($filename, PATHINFO_FILENAME)
            : $title;

        $slug = $this->slugify($base);
        $name = sprintf('%s-%s.%s', $slug, substr($suffix, 0, 8), $extension);

        return $directory === ''
            ? $name
            : $directory . '/' . $name;
    }

    private function slugify(string $value): string
    {
        if (function_exists('iconv')) {
            $normalized = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            if ($normalized !== false) {
                $value = $normalized;
            }
        }

        $value = strtolower($value);
        $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? 'document';
        $value = trim($value, '-');

        return $value !== '' ? substr($value, 0, 48) : 'document';
    }

    private function folderNote(ConversationEntity $conversation): string
    {
        $folder = $conversation->getWorkFolder();

        return $folder === null ? '' : sprintf(' It is also saved in the work folder "%s".', $folder->getName());
    }
}
