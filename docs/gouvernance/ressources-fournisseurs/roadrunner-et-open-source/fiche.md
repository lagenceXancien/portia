# RoadRunner et composants open source — socle technique de Portia

Vérifié le 19/10/2026. Pas d'entité contractante : logiciels sous licence libre, utilisés sur nos serveurs. Droit applicable : celui de chaque licence (aucune clause de juridiction dans MIT, BSD, LGPL, GPL).

## Ce que Portia leur envoie
Rien : ce sont des logiciels qui tournent chez nous (serveur et navigateur des utilisateurs). Aucune donnée ne part vers leurs auteurs.

## Documents de référence
| Composant | Rôle dans Portia | Licence (lien officiel) | Copie locale |
|---|---|---|---|
| RoadRunner 2025.1.15 (+ `spiral/roadrunner-worker`) | Serveur d'application PHP et workers Temporal | MIT — https://github.com/roadrunner-server/roadrunner/blob/master/LICENSE | docs/2026-10-19_licence-roadrunner.txt |
| Symfony 7.x (composants) | Briques PHP (console, HTTP, cache, mailer…) | MIT — https://github.com/symfony/symfony/blob/7.4/LICENSE | docs/2026-10-19_licence-symfony.txt |
| Tiptap 3.x | Éditeur de documents | MIT — https://github.com/ueberdosis/tiptap/blob/main/LICENSE.md (le cœur ; les extensions « Pro » payantes ont d'autres conditions, non utilisées) | docs/2026-10-19_licence-tiptap.txt |
| Alpine.js 3.x | Interactions de l'interface | MIT — https://github.com/alpinejs/alpine/blob/main/LICENSE.md | docs/2026-10-19_licence-alpinejs.txt |
| FFmpeg (paquet de la distribution Linux du VPS) | Préparation audio/vidéo (réunions, montage) | LGPL 2.1+, ou GPL 2+ si compilé avec `--enable-gpl` — https://ffmpeg.org/legal.html | docs/2026-10-19_ffmpeg-licence.html |
| PHPWord 1.4.0 | Lecture/écriture .docx | LGPL-3.0 — https://github.com/PHPOffice/PHPWord/blob/master/LICENSE | docs/2026-10-19_licence-phpword.txt |
| smalot/pdfparser 2.12 | Lecture de PDF | LGPL-3.0 — https://github.com/smalot/pdfparser/blob/master/LICENSE.txt | docs/2026-10-19_licence-pdfparser.txt |
| nette/utils, schema, php-generator | Dépendances PHP | Au choix BSD-3-Clause, GPL-2.0 ou GPL-3.0 — https://github.com/nette/utils/blob/master/license.md | docs/2026-10-19_licence-nette.txt |
| Temporal (serveur, CLI, SDK PHP) | Workflows | MIT — voir la fiche `temporal/` | — |

Inventaire au 19/10/2026 (composer.lock) : 128 paquets MIT, 11 Apache-2.0, 11 BSD-3-Clause, 3 au choix BSD/GPL (nette), 2 LGPL-3.0, 5 propriétaires (nos modules). Dépendances JavaScript de production (package-lock.json) : MIT, ISC, BSD, Apache, 0BSD ; deux paquets sans licence déclarée dans le fichier (`@ryangjchandler/alpine-tooltip`, `@tabler/icons-webfont`, MIT selon leurs dépôts, à confirmer). Le dépôt contient `scripts/generate-sbom.mjs` pour produire une nomenclature logicielle.

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner des modèles ? | Non, rien n'est transmis. | — |
| A-t-on le droit de les utiliser dans une offre SaaS commerciale ? | Oui pour toutes ces licences. Aucune n'est « réseau » (pas d'AGPL dans l'inventaire) : faire tourner le logiciel sur nos serveurs ne crée pas d'obligation de publier notre code. | Licences listées |
| Quand naissent des obligations ? | **Quand on distribue** le logiciel. Le JavaScript (Tiptap, Alpine…) est envoyé au navigateur : c'est une distribution, donc garder les mentions de copyright MIT (dans le bundle ou une page « licences tierces »). Les composants serveur (RoadRunner, Symfony, FFmpeg, PHPWord, pdfparser) ne sont pas distribués en SaaS. | Licences MIT, LGPL, GPL |
| FFmpeg : LGPL ou GPL ? | Le paquet des distributions Linux courantes est généralement compilé avec `--enable-gpl`, donc sous GPL ; à vérifier avec `ffmpeg -version` sur le VPS (ligne « configuration »). Sans distribution du binaire, pas d'obligation. | https://ffmpeg.org/legal.html |
| LGPL (PHPWord, pdfparser) | Sans obligation tant qu'on ne livre pas le code ; si on livre Portia à un client en installation, fournir la licence et permettre le remplacement de la bibliothèque. | Licences LGPL-3.0 |
| Nette (BSD ou GPL) | On peut choisir BSD-3-Clause : simple mention de copyright. | license.md |
| Garantie / responsabilité | Aucune : tous ces logiciels sont fournis « as is ». | Licences |

## Points d'attention pour Portia
- Ajouter une page ou un fichier **« licences tierces »** (mentions MIT/BSD) servi avec le front, et vérifier que la compilation Vite conserve les commentaires `@license`.
- Si Portia est un jour livrée **en installation chez un client** (et non en SaaS) : obligations LGPL (PHPWord, pdfparser) et GPL (FFmpeg, s'il est livré) à traiter ; choisir explicitement BSD pour nette.
- Ne pas ajouter de dépendance AGPL ou SSPL sans revue : elles imposeraient de publier le code même en SaaS.
- Tiptap : ne pas utiliser les extensions Pro sans abonnement.

## Fichiers du dossier
- docs/2026-10-19_licence-roadrunner.txt — licence MIT de RoadRunner
- docs/2026-10-19_licence-symfony.txt — licence MIT de Symfony
- docs/2026-10-19_licence-tiptap.txt — licence MIT de Tiptap
- docs/2026-10-19_licence-alpinejs.txt — licence MIT d'Alpine.js
- docs/2026-10-19_ffmpeg-licence.html — page juridique officielle de FFmpeg (LGPL/GPL, liste de contrôle)
- docs/2026-10-19_licence-phpword.txt — licence LGPL-3.0 de PHPWord
- docs/2026-10-19_licence-pdfparser.txt — licence LGPL-3.0 de pdfparser
- docs/2026-10-19_licence-nette.txt — licence au choix BSD/GPL de Nette
