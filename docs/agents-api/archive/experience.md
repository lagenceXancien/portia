# Expérience conversationnelle des missions

La demande produit du 12 septembre 2026 précise la direction : une expérience de travail comparable à Codex, intégrée à l'expérience agentique existante d'Avatawork. Le parcours de lancement en trois étapes est remplacé par une conversation avec un composeur persistant.

## Parcours retenu

- Décrire une tâche dans le composeur ; ajouter les documents avec le trombone et choisir un assistant si nécessaire.
- Au premier envoi, confirmer le plafond dans le même écran. La saisie reste visible et est conservée en cas d'erreur.
- Suivre les actions dans le fil ; les autorisations présentent le contenu proposé, le compte et la destination disponibles avant décision.
- Ajouter des précisions ou arrêter la mission depuis le composeur. Les livrables apparaissent dans la conversation.
- Retrouver les missions dans l'historique. Les paramètres d'assistants, d'automatisation et de comptes restent accessibles séparément.
- Une reprise après clôture demande de sélectionner le contexte autorisé ; le plafond existant et les dépenses précédentes restent attachés à la mission.

## Réutilisation effective

`snippets/chat/composer-frame-class.twig` est partagé entre le chat, le composeur de l'éditeur et Missions. `snippets/chat/activity-rail.twig` est partagé entre les messages du chat et l'activité des missions. Les couleurs, bordures, boutons, champs, icônes et le composant Markdown proviennent du socle Avatawork.

L'interface doit continuer à évoluer dans ces composants partagés. Les écrans de configuration ne doivent pas devenir le parcours principal de l'utilisateur ordinaire.

## Vérifications locales

Le scénario `node scripts/qa-missions-ui.mjs` rend le véritable template et le JavaScript Missions dans Chromium, avec des réponses API simulées : ordinateur, mobile, choix des sources, consentement au plafond, erreur puis nouvel essai avec la même clé, conservation de la saisie et autorisation affichée dans le fil. Le rapport et les captures sont dans `var/reports/missions-ui/`.

Ce scénario isole le contenu Missions et ne reproduit pas toute la navigation authentifiée d'Avatawork.

Le banc `scripts/run-release-authenticated-e2e.mjs` traverse également la véritable authentification et les routes : import privé depuis une préparation, refus des autres comptes, mission traitée par un processus PHP indépendant après fermeture de la page, règlement dans Billing, réouverture de la conversation sur mobile et revue Privacy propriétaire/plateforme. La capture `var/reports/missions-ui/authenticated-mobile.png` est issue de cette application authentifiée ; elle a été inspectée sans débordement horizontal.

La conversation demandée charge avant les réglages secondaires. Une exécution terminée ferme son flux. Les livrables restreints n’affichent ni lien de téléchargement ni contenu inaccessible. Le banc authentifié couvre clavier, retour du focus, révocation de la vue, transferts, mobile et administration. Le fournisseur est simulé : ces essais ne qualifient ni OpenAI ni les opérations externes réelles. La production demeure désactivée.
