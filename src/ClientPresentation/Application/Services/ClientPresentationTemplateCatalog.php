<?php

declare(strict_types=1);

namespace ClientPresentation\Application\Services;

final class ClientPresentationTemplateCatalog
{
    /**
     * Runs in a web request only (list and apply handlers): the starter
     * blocks are written in the person's language when a template is
     * applied, then stored as their own content.
     *
     * @return array<int,array<string,mixed>>
     */
    public function all(): array
    {
        // The three goals of « Créer → Présentation » (22/11), filled by hand when the AI does not write.
        return [
            $this->template(
                'progress_report',
                __('Where we stand'),
                __('What is done, what is in progress, what waits for an answer.'),
                'chart-line',
                [
                    $this->header(__('Where we stand'), 1),
                    $this->hint(__('In two sentences, where the project is today.')),
                    $this->header(__('Done so far'), 2),
                    $this->hint(__('Completed work, delivered assets and decisions made.')),
                    $this->header(__('In progress'), 2),
                    $this->hint(__('Active tasks and points to watch.')),
                    $this->header(__('Waiting for your answer'), 2),
                    $this->hint(__('The decisions or approvals you expect from the reader.')),
                ]
            ),
            $this->template(
                'asset_gallery',
                __('Show our creations'),
                __('The images, videos and documents of the project, each introduced.'),
                'photo',
                [
                    $this->header(__('Show our creations'), 1),
                    $this->hint(__('A word on what you show, and how to read it.')),
                    $this->header('Images', 2),
                    $this->hint(__('Drop the visuals to review here.')),
                    $this->header(__('Videos'), 2),
                    $this->hint(__('Drop the videos to watch here.')),
                    $this->header('Documents', 2),
                    $this->hint(__('Drop reference files or notes here.')),
                    $this->quote(__('Comment directly on a creation: all the feedback stays in one place.')),
                ]
            ),
            $this->template(
                'client_proposal',
                __('Make a proposal'),
                __('The need, what we propose, the timeline and the decision expected.'),
                'file-description',
                [
                    $this->header(__('Make a proposal'), 1),
                    $this->hint(__('The need you heard, and what you propose in one sentence.')),
                    $this->header(__('Proposed scope'), 2),
                    $this->hint(__('The deliverables you propose, one per line.')),
                    $this->header(__('Timeline'), 2),
                    $this->hint(__('List the key milestones, dependencies, and important dates.')),
                    $this->header(__('Expected decision'), 2),
                    $this->hint(__('Say clearly what you expect the reader to approve.')),
                ]
            ),
        ];
    }

    public function content(string $key): ?array
    {
        foreach ($this->all() as $template) {
            if ($template['key'] === $key) {
                return [
                    'time' => (int) floor(microtime(true) * 1000),
                    'blocks' => $template['blocks'],
                    'version' => '2.0.0',
                ];
            }
        }

        return null;
    }

    private function template(string $key, string $title, string $description, string $icon, array $blocks): array
    {
        return [
            'key' => $key,
            'title' => $title,
            'description' => $description,
            'icon' => $icon,
            'blocks' => $blocks,
        ];
    }

    private function header(string $text, int $level): array
    {
        return [
            'id' => $this->id('heading'),
            'type' => 'header',
            'data' => [
                'text' => $text,
                'level' => $level,
            ],
        ];
    }

    /** An empty line showing, in grey, what to write there; typing replaces it. */
    private function hint(string $text): array
    {
        return [
            'id' => $this->id('paragraph'),
            'type' => 'paragraph',
            'data' => ['text' => '', 'hint' => $text],
        ];
    }

    private function quote(string $text): array
    {
        return [
            'id' => $this->id('quote'),
            'type' => 'quote',
            'data' => [
                'text' => $text,
                'caption' => '',
            ],
        ];
    }

    private function id(string $prefix): string
    {
        return $prefix . '-' . bin2hex(random_bytes(4));
    }
}
