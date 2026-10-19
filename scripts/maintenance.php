<?php

declare(strict_types=1);

// Page servie à la place du site pendant un déploiement, et laissée en place
// si un déploiement échoue en cours de route. Voir scripts/deploy-remote.sh.

http_response_code(503);
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('Retry-After: 120');

?><!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Avatawork — Maintenance</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; font: 16px/1.5 system-ui, sans-serif; background: #0f172a; color: #e2e8f0; }
        main { width: min(34rem, calc(100% - 3rem)); padding: 2rem; border: 1px solid #334155; border-radius: 1rem; background: #111827; box-shadow: 0 1rem 3rem rgba(0,0,0,.3); }
        h1 { margin-top: 0; font-size: 1.5rem; }
        p { margin-bottom: 0; color: #cbd5e1; }
    </style>
</head>
<body>
<main>
    <h1>Mise à jour en cours</h1>
    <p>Avatawork revient dans quelques instants. Merci de réessayer bientôt.</p>
</main>
</body>
</html>
