<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap/autoload.php';
$layout = '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/fixture.css">{% include "snippets/css-variables.twig" %}<style>[x-cloak]{display:none!important}</style></head><body><main class="max-w-6xl mx-auto p-4 sm:p-8 flex min-h-screen" x-data="{{ xdata }}">{% block template %}{% endblock %}</main><script src="/fixture.js"></script></body></html>';
$twig = new \Twig\Environment(new \Twig\Loader\ChainLoader([new \Twig\Loader\ArrayLoader(['/layouts/main.twig' => $layout]), new \Twig\Loader\FilesystemLoader(dirname(__DIR__) . '/resources/views')]), ['autoescape' => 'html']);
echo $twig->render('/templates/app/missions.twig', ['missions_enabled' => true]);
