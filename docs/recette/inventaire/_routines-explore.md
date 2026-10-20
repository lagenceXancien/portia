Rapport d'exploration du code des Routines (lecture seule, 12/10) — à intégrer dans 07-agents-routines.md.
Contenu complet reçu dans la session principale ; résumé des faits vérifiés :

- Page /app/routines (veille.twig, veille.js watchApp). /app/veille et /app/missions sans id redirigent. Accès : watch_enabled (option web_monitor + forfait watch.is_enabled, défaut false) OU agents_enabled.
- Onglets « Les vôtres » / « Modèles ». Recherche (300 ms), filtre État (Actives, À surveiller, En retard, En pause, Dégradées, En erreur, Archivées ; pour les routines d'Agent seuls Actives/À surveiller/En pause/En erreur ont un effet), tri Le plus récent / Nom.
- « Nouvelle routine » : Veille (si veille ouverte) ou Routine d'Agent (si Agents ouverts).
- Ligne de routine : nom, Agent · rythme, badge (Actif, En pause, À vérifier, Reprise à confirmer, Terminée), prochaine exécution. Menu … : Modifier, Lancer une fois maintenant, Prolonger d'un an (si mandat à renouveler), Pause/Réactiver, Supprimer (fenêtre de confirmation, accord retiré, résultats gardés). Pas de Dupliquer.
- Modèles : modèles admin + tuile « Surveiller un sujet » (veille). Un clic préremplit le formulaire.
- Formulaire : Nom (120), Instructions (20 000), Dossier (option), Agent (seulement les Agents automatisables ; sinon message admin). Rythme : Chaque heure (si l'admin l'autorise), Chaque jour, En semaine (défaut), Chaque semaine + jour, Une seule fois + date, Aucune planification ; Heure (défaut 09:00). Pas de mensuel, pas de cron, fuseau du navigateur. Mandat 365 jours.
- « Ajouter un autre déclencheur » : Document ajouté au dossier, Nouvelle version SharePoint (dossier requis), Appeler via l'API (jeton affiché une seule fois, exemple curl ; POST /api/routines/{id}/fire, 1 appel/min).
- Onglets Connecteurs (outils autorisés par l'admin pour l'Agent, à connecter dans Réglages > Connexions), Comportement (budget max par exécution ; vide = 3 × l'estimation ; plafond admin affiché), Notifications (me notifier à la fin, défaut oui ; « Seulement s'il y a quelque chose à signaler »).
- Exécutions : 20 dernières, date, résumé, crédits, issue (Livré, Terminé sans fichier, Non fait, Livré · plafond atteint, Arrêté au plafond, Échoué, Arrêté, En cours), lien vers la conversation. Conseil de budget « Relever à N crédits » si les 5 dernières frôlent le plafond.
- Avertissement selon connecteurs (sans demander, écriture, lecture seule).
- Depuis le chat : carte de proposition (Activer, Annuler, Personnaliser dans Routines), expire en 7 jours, jusqu'à 365 jours.
- Moteur : forfait = 10 routines actives par espace, 50 exécutions / 24 h (réglables /admin/plans). Plafond abaissé automatiquement à 1,5 × la plus chère des 5 dernières. Chaque exécution ouvre sa conversation « <nom> · jj/mm HH:MM », relit les documents livrés la fois précédente. Pas de nouvel essai automatique ; échec d'envoi → « À vérifier » + alerte ; créneau manqué → « Reprise à confirmer ». Connecteur manquant → exécution sautée sans frais. En routine, connecteurs en lecture seule uniquement.
- Notifications : cloche + e-mail (fin, arrêt avec raison).
- Routine qui écrit une page : créée depuis le chat d'un document ; menu « Routines de cette page » dans l'éditeur.
- Admin : /admin/routine-templates (modèles : nom, description, instructions, Agent, icône, rythme, heure, connecteurs attendus, seulement si à signaler ; Nouveau/Modifier/Retirer) ; /admin/agents/{id} section « Routines · Automatisable » (activer, budget max, autoriser « chaque heure », banc d'essai mode Automatisé) ; /admin/plans limites ; /admin/status carte veille. Pas de vue admin des routines des utilisateurs.
- Veille (ancienne, toujours là si activée) : assistant 3 étapes (dossier + nom ; mode URL connues / Sujet / Hybride ; fréquence 12 h / jour / semaine, heure de synthèse, alerte immédiate, synthèse quotidienne). Fiche : Lancer maintenant, Chronologie / Exécutions / À vérifier, signaux (fiabilité, nouveauté, source officielle, preuves), actions Acquitter / Utile / Faux positif, synthèses, chat de suivi. Réglages : fréquence 1 h à 1 semaine, niveau de filtrage, fiabilité 85–100 %, nouveauté 70–100 %.

Écarts (code) :
1. Avec notifications coupées, même un échec n'est pas signalé alors que l'écran promet le contraire (MissionTriggers.php:316-321, veille.twig:452).
2. Avertissement « y compris leurs actions d'écriture » affiché alors qu'en routine seules les lectures sont données (AgentConnectors::offered, MissionService.php:112).
3. « Personnaliser dans Routines » perd la page liée, la conversation, le dossier et la date de fin (AgentSchedules.php:134-151, veille.js:541-555).
4. Menu Routines masqué si la veille est fermée au forfait, même avec les Agents (navigation.twig:84/116) ; « Nouveau → Routine » ouvre l'assistant de veille.
5. ?new ouvre l'assistant de veille sans vérifier qu'elle est ouverte.
6. Anciens déclencheurs « événement » : Modifier ouvre le formulaire mais l'enregistrement échoue.
7. Modifier une routine bloquée/terminée la réactive sans contrôler la limite du forfait (AgentSchedules.php:176).
8. « Lancer une fois maintenant » fonctionne sur une routine en pause.
9. Modèles admin « Chaque semaine » sans choix du jour (toujours lundi).
10. Modèle ou proposition « Chaque heure » : l'option s'affiche même si l'Agent ne l'autorise pas, puis l'enregistrement échoue.
11. E-mails de routine sans la mise en page des e-mails (objet répété dans le corps).
12. « ne s'exécute plus » dit pour la limite du jour ou un connecteur manquant, qui ne sautent qu'une exécution.
13. Libellés incohérents (Lancer maintenant / Lancer une fois maintenant / Exécuter maintenant ; « Actif », « Arrêté » au masculin).
15. Aucun lien direct vers une routine d'Agent (« Modifier » de l'éditeur et e-mails mènent à la liste).
16. Fréquences de veille différentes entre création et réglages.
17. Consignes cachées envoyées à l'Agent en français seulement, détection « Non fait » / « rien à signaler » en français.
