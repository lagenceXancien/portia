<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * What the AI follows in a document (e13): the page's « Instructions » block,
 * then its folder's instructions (with the brand kit's tone, signature and
 * legal lines). The page wins where they differ. Neither is ever written into
 * the page, its Markdown or what the client sees.
 */
final class DocumentInstructions
{
    public const BLOCK = 'instructions';

    public function __construct(private ?EntityManagerInterface $em = null)
    {
    }

    /** @return array{page:string,folder:string,folder_name:string} */
    public function of(DocumentEntity $document): array
    {
        $page = [];
        foreach ($document->getEditorValue()['blocks'] ?? [] as $block) {
            if (($block['type'] ?? '') === self::BLOCK) {
                $page[] = self::plain((string) ($block['data']['text'] ?? ''));
            }
        }

        $folder = $this->folderOf($document);
        $lines = [];
        // The kit is the project's style: followed only in a page made with it on (lot 8 of « Projets »).
        if ($folder !== null && $document->getMeta('project_style') === true) {
            // The kit is set on the Projet; its folders use it.
            $kit = ($folder->getRootProject() ?? $folder)->getBrandKit();
            if (($kit['instructions'] ?? '') !== '') { $lines[] = $kit['instructions']; }
            if (($kit['tone'] ?? '') !== '') { $lines[] = 'Tone: ' . $kit['tone']; }
            if (($kit['tagline'] ?? '') !== '') { $lines[] = 'Signature: « ' . $kit['tagline'] . ' »'; }
            if (($kit['legal'] ?? '') !== '') { $lines[] = 'Legal lines, word for word: ' . $kit['legal']; }
        }

        return [
            'page' => trim(implode("\n\n", array_filter($page))),
            'folder' => trim(implode("\n", $lines)),
            'folder_name' => $folder?->getName() ?? '',
        ];
    }

    /** The instructions as a prompt reads them, or '' when there are none. */
    public function prompt(DocumentEntity $document): string
    {
        $instructions = $this->of($document);
        $parts = [];
        if ($instructions['page'] !== '') {
            $parts[] = "This page's instructions (they come first):\n" . $instructions['page'];
        }
        if ($instructions['folder'] !== '') {
            $parts[] = 'Instructions of the folder « ' . $instructions['folder_name'] . " » (the page's win where they differ):\n"
                . $instructions['folder'];
        }

        return implode("\n\n", $parts);
    }

    /** The block's inline HTML as plain text, its line breaks kept. */
    public static function plain(string $html): string
    {
        $text = preg_replace('#<br\s*/?>#i', "\n", $html) ?? $html;

        return trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private function folderOf(DocumentEntity $document): ?WorkFolderEntity
    {
        if ($document->getWorkFolder() !== null) {
            return $document->getWorkFolder();
        }

        $id = $document->getMeta('work_folder_id');
        if ($this->em === null || !is_string($id) || trim($id) === '') {
            return null;
        }

        try {
            $folder = $this->em->find(WorkFolderEntity::class, new Id(trim($id)));
        } catch (Throwable) {
            return null;
        }

        return $folder instanceof WorkFolderEntity
            && $folder->getWorkspace()->getId()->equals($document->getWorkspace()->getId()) ? $folder : null;
    }
}
