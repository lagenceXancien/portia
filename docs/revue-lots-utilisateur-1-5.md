# Revue des lots utilisateur 1 à 5 — 20 septembre 2026

## Verdict

Corrigé en code et contrôlé sans appel fournisseur. La recette de lancement avec un agent réellement accessible reste à effectuer dès qu'un compte fournisseur disposera de crédits.

## Méthode et limites

Lecture du plan `parcours-utilisateur-agents.md`, des contrats de préparation/lancement, du catalogue, du suivi et des vues. Inspection de l'application réelle dans Chrome : page Missions, formulaire vide et entrée depuis le dossier « Recette agent ». Aucun lancement fournisseur, aucune dépense, aucune modification des configurations administratives.

Tests exécutés après correction : PHPUnit sur tout `tests/Unit/AgentWork` : 295 tests, 1 000 assertions, réussis. Vitest sur `tests/js/missions.test.js` : 19 tests réussis. La compilation Vite réussit également. L'application réelle confirme le formulaire, la liste des missions et le contexte de dossier ; aucun lancement fournisseur, aucune dépense, aucune modification des configurations administratives.

L'espace actuellement ouvert n'expose aucun agent disponible. Le récapitulatif avec agent, l'exécution, les coûts et les livrables n'ont donc pas pu être validés visuellement. Mobile, thème sombre et lecteur d'écran restent à vérifier.

## Écarts corrigés

### P1 — Le dossier affiché ne correspond pas au contexte transmis (lot 5)

Le contexte transmis ouvre maintenant une ligne V5 « Dossier actuel » avec les actions « Modifier » et « Retirer ». Le modèle de sélection est synchronisé une fois les dossiers chargés et retrouve aussi le libellé du dossier lorsque l'entrée vient d'une URL. Le retrait efface bien la source avant toute préparation ; le remplacement modifie la source confirmée.

### P1 — Le serveur réintroduit le dossier de conversation (lots 3 et 5)

Le dossier de la conversation n'est plus ajouté côté serveur. Seul le dossier qui apparaît dans la fenêtre et que l'utilisateur conserve est inclus dans la proposition.

### P1 — Une proposition peut créer deux missions lors de confirmations concurrentes (lots 2 et 3)

Le lancement porte désormais une clé stable dérivée de l'identifiant de proposition. Deux clics ou une réponse HTTP perdue retrouvent donc la même mission ; le stockage relit aussi la ligne gagnante lors d'une collision de clé.

### P1 — Les missions manuelles disparaissent de la liste (lots 2 et 5)

La page est maintenant intitulée « Missions » et charge toutes les missions autorisées, avec une liste « Missions récentes ». Les automatismes restent une section distincte sur la même page.

### P1 — Le lot 4 n'implémente pas la classification prévue

La sélection distingue désormais la réponse à donner dans le chat, une demande trop vague qui appelle une précision, une proposition nette et le choix manuel. Une question contenant une action à réaliser reste une mission possible ; un mot commun seul ne suffit pas à proposer un agent.

### P2 — La conversation manque dans le récapitulatif final (lot 3)

La conversation actuelle figure désormais dans le récapitulatif et les trente derniers messages non vides sont préparés comme contexte borné, après confirmation de l'utilisateur. Aucun contenu n'est envoyé pendant la simple sélection de l'agent.

### P2 — Les documents ne se gèrent pas complètement (lot 5)

La zone reprend le motif V5 déjà utilisé dans les sources : zone pointillée, bouton de parcours et overlay `x-dropzone`. Chaque dépôt ajoute les nouveaux fichiers sans dupliquer les précédents, chaque ligne peut être retirée et `x-dropzone` nettoie désormais ses écouteurs à la fermeture.

## État par lot

| Lot | Évaluation après correction |
| --- | --- |
| 1 — Lancement par agent | Sources explicites, résolution serveur et profil figé conservés. Recette fournisseur en attente de crédits. |
| 2 — Choix manuel | Présent, suivi manuel visible et lancement idempotent. |
| 3 — Accord initial | Acceptation, expiration, périmètre visible et lancement unique couverts. |
| 4 — Intention | Réponse chat, précision, proposition et choix manuel distingués. |
| 5 — Chat/dossiers | Entrées, dossier modifiable/retraitable, contexte conversationnel et documents cumulables couverts. |

## Conditions de validation

Tester un agent accessible avec fournisseur simulé ou approvisionné : double confirmation concurrente, réponse perdue, récapitulatif final, exécution, coûts et livrables. Effectuer ensuite la recette mobile, thème sombre et lecteur d'écran.
