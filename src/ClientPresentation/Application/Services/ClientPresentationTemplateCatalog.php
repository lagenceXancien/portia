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
        return [
            $this->template(
                'project_presentation',
                __('Project presentation'),
                __('A clear structure to present the context, goals, deliverables, and next steps.'),
                'briefcase',
                [
                    $this->header(__('Project presentation'), 1),
                    $this->hint(__('Present the folder’s context, the client’s goals, and what’s at stake.')),
                    $this->header(__('Goals'), 2),
                    $this->hint(__('The main goal, the expected deliverables and the success criteria.')),
                    $this->header(__('Selected assets'), 2),
                    $this->hint(__('Drag the images, videos, documents, or deliverables to present here.')),
                    $this->header(__('Next steps'), 2),
                    $this->hint(__('Client approval, possible revisions and the delivery date.')),
                ]
            ),
            $this->template(
                'creative_delivery',
                __('Creative delivery'),
                __('Built to present visuals, videos, creative variants, and production notes.'),
                'palette',
                [
                    $this->header(__('Creative delivery'), 1),
                    $this->hint(__('Add a short statement of intent and the scope of the delivery.')),
                    $this->header(__('Main selection'), 2),
                    $this->hint(__('Drag the final assets into this section.')),
                    $this->header(__('Variants and options'), 2),
                    $this->hint(__('Present useful alternatives or directions you didn’t pursue.')),
                    $this->quote(__('Please comment directly on the relevant assets so all feedback stays in one place.')),
                ]
            ),
            $this->template(
                'client_proposal',
                __('Client proposal'),
                __('Proposal format with promise, scope, deliverables, timeline, and expected decision.'),
                'file-invoice',
                [
                    $this->header(__('Client proposal'), 1),
                    $this->hint(__('Summarize the opportunity, the client’s need, and the proposed solution.')),
                    $this->header(__('Proposed scope'), 2),
                    $this->hint(__('The deliverables you propose, one per line.')),
                    $this->header(__('Timeline'), 2),
                    $this->hint(__('List the key milestones, dependencies, and important dates.')),
                    $this->header(__('Expected decision'), 2),
                    $this->hint(__('Explain clearly what the client needs to approve.')),
                ]
            ),
            $this->template(
                'progress_report',
                __('Progress report'),
                __('To show what’s done, what’s left, and the blocking decisions.'),
                'chart-line',
                [
                    $this->header(__('Progress report'), 1),
                    $this->hint(__('A short summary of the period this report covers.')),
                    $this->header(__('Done so far'), 2),
                    $this->hint(__('Completed work, delivered assets and decisions made.')),
                    $this->header(__('In progress'), 2),
                    $this->hint(__('Active tasks and points to watch.')),
                    $this->header(__('To approve'), 2),
                    $this->hint(__('List the decisions or approvals needed from the client.')),
                ]
            ),
            $this->template(
                'asset_gallery',
                __('Asset gallery'),
                __('A simple presentation focused on images, videos, documents, and deliverables.'),
                'layout-grid',
                [
                    $this->header(__('Asset gallery'), 1),
                    $this->hint(__('Drag the folder’s assets into the order you want them read.')),
                    $this->header('Images', 2),
                    $this->hint(__('Drop the visuals to review here.')),
                    $this->header(__('Videos'), 2),
                    $this->hint(__('Drop the videos to watch here.')),
                    $this->header('Documents', 2),
                    $this->hint(__('Drop reference files or notes here.')),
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
