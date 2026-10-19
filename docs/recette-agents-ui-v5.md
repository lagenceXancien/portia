# Recette UI agents — Portia V5

19 septembre 2026.

## Périmètre

Parcours OpenAI/Claude ajoutés pour les agents : administration, capacités d’exécution, assistants, automatismes, suivi multiagent, mémoires, transfert vers Claude et consolidation Dreams. Les studios et Canva des travaux précédents ne font pas partie de cette recette.

## Compositions réutilisées

- Tokens existants de `resources/assets/css/theme.css` : contenu, contenu secondaire, lignes, fond principal, intermédiaire, succès, échec.
- Primitives existantes : `box`, `input`, `button`, `badge`, `tabs`, `modal`, `x-avatar`, `x-markdown`, `x-time`, stats et spinner.
- Macros `snippets/forms/agent-controls.twig` pour labels associés, aides de saisie, champs et cases à cocher accessibles au clavier.
- Aucun nouveau système de couleurs, de boutons ou de fenêtres.

## Changements

- Configuration Claude structurée en environnement, équipe, skills, mémoire, évaluations, dépôts et connexions. Tarifs dans leur étape dédiée.
- Choix du moteur explicite, modèles filtrés et réglages OpenAI masqués pour Claude.
- Diagnostic de connexion lisible, import de skill avec erreurs locales, résumé de compatibilité des plugins.
- Mémoires avec navigation liste/détail/édition/historique et confirmation d’effacement distincte. Sélection des assistants et dossiers par nom.
- Transfert et Dreams présentés dans les fenêtres V5 ; contrôles désactivés lorsque les prérequis manquent.
- Suivi : environnement, skills, fils des spécialistes et évaluations automatiques.
- Assistants : badges des capacités Claude et indication de l’environnement privé.

## Vérifications

- 393 templates Twig : aucune erreur.
- 77 tests JavaScript : réussite, dont 7 nouveaux tests sur la préservation des configurations, les rôles, le filtrage des modèles et les réponses mémoire obsolètes.
- Suite PHP AgentWork après adaptation de la projection assistant : 267 tests, 916 assertions, réussite.
- Build Vite réussi (avertissements existants sur `::highlight` et la taille de certains bundles).
- Recette navigateur sur les templates/JS de production avec données fictives : administration, configuration remplie, assistant, suivi, mémoires/édition/historique, transfert et Dreams. Contrôles desktop et mobile 390 × 844, thèmes clair et sombre.
- Corrigé pendant la recette : environnement OpenAI affiché dans Claude, modèle du spécialiste non sélectionné après le chargement des options, état de chargement des cibles mémoire et erreurs de lecture ZIP.

## Limites de validation

La session sur `avatawork.localhost` redirige vers la connexion. Les pages authentifiées n’ont donc pas pu être revalidées avec les données réelles. Aucun appel Anthropic ni lancement de mission facturé n’a été effectué. La recette visuelle utilise des réponses fictives, elle ne qualifie pas l’accès fournisseur.

## Rejouer sans clé API

`node scripts/build-agents-v5-ui-fixture.mjs` génère la recette sous `var/reports/agents-v5-ui`. Servir ce dossier avec un serveur HTTP local. Le script importe les composants réels et leurs styles compilés ; aucune donnée de l’application n’est modifiée.
