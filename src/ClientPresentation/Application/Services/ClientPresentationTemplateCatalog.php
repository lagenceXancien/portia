<?php

declare(strict_types=1);

namespace ClientPresentation\Application\Services;

final class ClientPresentationTemplateCatalog
{
    /**
     * @return array<int,array<string,mixed>>
     */
    public function all(): array
    {
        return [
            $this->template(
                'project_presentation',
                'Présentation projet',
                'Structure claire pour présenter le contexte, les objectifs, les livrables et les prochaines étapes.',
                'briefcase',
                [
                    $this->header('Présentation projet', 1),
                    $this->paragraph('Présentez le contexte du dossier, les objectifs du client et les enjeux principaux.'),
                    $this->header('Objectifs', 2),
                    $this->list(['Objectif principal', 'Livrables attendus', 'Critères de réussite']),
                    $this->header('Assets sélectionnés', 2),
                    $this->paragraph('Glissez ici les images, vidéos, documents ou livrables à présenter.'),
                    $this->header('Prochaines étapes', 2),
                    $this->list(['Validation client', 'Corrections éventuelles', 'Date de livraison']),
                ]
            ),
            $this->template(
                'creative_delivery',
                'Livraison créative',
                'Pensé pour présenter des visuels, vidéos, variantes créatives et notes de production.',
                'palette',
                [
                    $this->header('Livraison créative', 1),
                    $this->paragraph('Ajoutez une courte note d’intention et le périmètre de la livraison.'),
                    $this->header('Sélection principale', 2),
                    $this->paragraph('Glissez les assets finalisés dans cette section.'),
                    $this->header('Variantes et options', 2),
                    $this->paragraph('Présentez les alternatives utiles ou les pistes non retenues.'),
                    $this->quote('Merci de commenter directement les assets concernés pour centraliser les retours.'),
                ]
            ),
            $this->template(
                'client_proposal',
                'Proposition client',
                'Format proposition avec promesse, périmètre, livrables, calendrier et décision attendue.',
                'file-invoice',
                [
                    $this->header('Proposition client', 1),
                    $this->paragraph('Résumez l’opportunité, le besoin client et la solution proposée.'),
                    $this->header('Périmètre proposé', 2),
                    $this->list(['Livrable 1', 'Livrable 2', 'Livrable 3']),
                    $this->header('Calendrier', 2),
                    $this->paragraph('Indiquez les jalons clés, dépendances et dates importantes.'),
                    $this->header('Décision attendue', 2),
                    $this->paragraph('Expliquez clairement ce que le client doit valider.'),
                ]
            ),
            $this->template(
                'progress_report',
                'Rapport d’avancement',
                'Pour montrer ce qui a été fait, ce qui reste à faire et les décisions bloquantes.',
                'chart-line',
                [
                    $this->header('Rapport d’avancement', 1),
                    $this->paragraph('Synthèse courte de la période couverte par ce rapport.'),
                    $this->header('Fait', 2),
                    $this->list(['Travail terminé', 'Assets livrés', 'Décisions prises']),
                    $this->header('En cours', 2),
                    $this->list(['Tâches actives', 'Points à surveiller']),
                    $this->header('À valider', 2),
                    $this->paragraph('Listez les arbitrages ou validations nécessaires côté client.'),
                ]
            ),
            $this->template(
                'asset_gallery',
                'Galerie d’assets',
                'Une présentation simple centrée sur les images, vidéos, documents et livrables.',
                'layout-grid',
                [
                    $this->header('Galerie d’assets', 1),
                    $this->paragraph('Glissez les assets du dossier dans l’ordre de lecture souhaité.'),
                    $this->header('Images', 2),
                    $this->paragraph('Déposez ici les visuels à inspecter.'),
                    $this->header('Vidéos', 2),
                    $this->paragraph('Déposez ici les vidéos à visionner.'),
                    $this->header('Documents', 2),
                    $this->paragraph('Déposez ici les fichiers ou notes de référence.'),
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

    private function paragraph(string $text): array
    {
        return [
            'id' => $this->id('paragraph'),
            'type' => 'paragraph',
            'data' => ['text' => $text],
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

    /**
     * @param array<int,string> $items
     */
    private function list(array $items): array
    {
        return [
            'id' => $this->id('list'),
            'type' => 'list',
            'data' => [
                'style' => 'unordered',
                'meta' => new \stdClass(),
                'items' => array_map(
                    static fn (string $item): array => [
                        'content' => $item,
                        'meta' => new \stdClass(),
                        'items' => [],
                    ],
                    $items
                ),
            ],
        ];
    }

    private function id(string $prefix): string
    {
        return $prefix . '-' . bin2hex(random_bytes(4));
    }
}
