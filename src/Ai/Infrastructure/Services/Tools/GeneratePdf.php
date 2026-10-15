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
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Pdf\SimplePdfGenerator;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class GeneratePdf extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'generate_pdf';

    public function __construct(
        private CdnInterface $cdn,

        #[Inject('option.features.tools.generate_pdf.is_enabled')]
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
        return 'Generates a downloadable PDF file on the server and attaches it to
        the assistant message. Use this only when the user explicitly asks for a
        PDF, downloadable report, proposal, checklist, contract, or any document
        that must be delivered as a PDF file. Prefer PDF for share-ready,
        print-ready, or non-editable deliverables. Always provide the final text
        that should appear inside the PDF.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'title' => [
                    'type' => 'string',
                    'description' => 'Short title shown at the top of the PDF.',
                ],
                'content' => [
                    'type' => 'string',
                    'description' => 'The complete document body that must be written into the PDF.',
                ],
            ],
            'required' => ['content'],
        ];
    }

    #[Override]
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string
    {
        return 'Call generate_pdf only when the user explicitly wants a PDF, or when they want a downloadable document that should be share-ready, print-ready, or non-editable. If the user explicitly asks for DOCX, Word, XLSX, Excel, HTML, Markdown, CSV, JSON, or XML, do not use generate_pdf. If the user asks for an editable text document, prefer DOCX through generate_document. If the user asks for a spreadsheet, table export, budget, pipeline, scorecard, or multi-sheet file, prefer XLSX through generate_document. Do not generate both PDF and another file unless the user asks for multiple formats. When calling generate_pdf, pass the final document contents, not a summary of the user request. After the PDF is generated, tell the user that the file is attached to the message and ready to download.';
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        $content = trim((string) ($params['content'] ?? ''));
        if ($content === '') {
            throw new CallException('Missing parameter: content');
        }

        $title = trim((string) ($params['title'] ?? ''));
        if ($title === '') {
            $title = $this->inferTitle($content);
        }

        $pdf = (new SimplePdfGenerator())->generate($title, $content);
        $name = $this->buildObjectKey($title, $workspace, $user);

        try {
            $this->cdn->write('/' . $name, $pdf);
        } catch (\Throwable $th) {
            throw new CallException('Unable to generate the PDF file.', previous: $th);
        }

        $file = new FileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($name),
            new Url($this->cdn->getUrl($name)),
            new Size(strlen($pdf))
        );
        $file->markAsVectorized();
        $file->addMeta('name', $title . '.pdf');

        return new CallResponse(
            sprintf(
                'PDF "%s" generated successfully. Tell the user that the PDF is attached to this message.' . $this->folderNote($conversation),
                $title
            ),
            new CreditCount(0),
            file: $file
        );
    }

    private function inferTitle(string $content): string
    {
        foreach (preg_split('/\r\n|\r|\n/', $content) ?: [] as $line) {
            $line = trim((string) preg_replace('/^\s*#{1,6}\s+/', '', trim($line)));
            if ($line !== '') {
                return function_exists('mb_substr')
                    ? mb_substr($line, 0, 80)
                    : substr($line, 0, 80);
            }
        }

        return 'Generated PDF';
    }

    private function buildObjectKey(
        string $title,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): string {
        $path = $this->cdn->generatePath('pdf', $workspace, $user);
        $directory = dirname($path);
        $directory = $directory === '.' ? '' : trim($directory, '/');
        $suffix = pathinfo($path, PATHINFO_FILENAME);
        $slug = $this->slugify($title);
        $filename = sprintf('%s-%s.pdf', $slug, substr($suffix, 0, 8));

        return $directory === ''
            ? $filename
            : $directory . '/' . $filename;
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
