# Audit des travaux avant recette réelle

> Audit historique. Des correctifs ont été implémentés ensuite : consulter le [suivi de mise en œuvre](implementation-progress.md) et le [suivi de clôture](archive/closure-status.md) pour l’état actuel. Les constats ci-dessous sont conservés comme référence de départ.

Date : 12 septembre 2026. Périmètre : code de travail actuel, suivi de clôture et rapports locaux. Audit en lecture du code ; aucune nouvelle campagne de tests, aucun appel fournisseur et aucune modification fonctionnelle pendant cet audit. Le fichier superviseur Temporal sans rapport avec cette livraison est exclu.

**Archive d’audit avant corrections.** Les constats ci-dessous décrivent les défauts observés avant la campagne finale. Leur résolution et les preuves du même état de code figurent dans [closure-status.md](archive/closure-status.md). La production reste soumise à la recette réelle sur VPS avec OpenAI et les intégrations.

Les constats ci-dessous distinguent : **confirmé dans le code**, **risque à reproduire**, **preuve de validation manquante**. Aucun taux de complétion ni délai n’est déduit du nombre de tests.

## 1. Finance et reprises — priorité avant essais payants

### F1 — Rejeu du règlement : montant calculé et débit persisté

**Confirmé dans le code ; scénario de panne à reproduire.** `MissionBilling::settle()` ajoute le montant nouvellement calculé au total même si la réservation est déjà réglée. Le service Billing ne modifie alors plus cette réservation. Le résultat retourné peut donc différer du débit historique si le montant fourni au rejeu a changé.

Exemple à tester : règlement de 20, interruption avant sauvegarde de la mission, reprise avec usage observé à 27. Le portefeuille doit rester débité de 20, la mission afficher 20 réglés et 7 absorbés ou à rapprocher, jamais 27 facturés au client. Vérifier aussi une réservation expirée parmi plusieurs réservations : elle ne doit pas consommer artificiellement la part à imputer aux réservations encore valides.

Preuves : [MissionBilling.php](../../src/AgentWork/Application/MissionBilling.php#L55), [CreditReservationSettlementService.php](../../src/Billing/Domain/Services/CreditReservationSettlementService.php#L207), [MissionRunner.php](../../src/AgentWork/Application/MissionRunner.php#L276).

Sortie : relire les règlements effectifs, conserver le cumul et couvrir réponse perdue, usage tardif et règlements partiels dans les véritables transactions Billing.

### F2 — Corrections détaillées et concurrence élargie

**Développement partiel et preuve manquante.** Le journal de restitution existe au niveau mission, mais ne porte pas l’attribution détaillée à une tentative et une opération. Les tests MySQL démontrent deux demandes sur un même mandat et deux restitutions identiques ; ils ne démontrent pas les courses entre mandats différents utilisant le même portefeuille, lancement, extension, annulation, expiration et règlement.

Preuves : [MissionCreditCorrections.php](../../src/AgentWork/Application/MissionCreditCorrections.php#L73), [qa-agents-mysql.php](../../scripts/qa-agents-mysql.php), rapport MySQL (`var/reports/agents-api-mysql-tests.txt`, produit par le script, non versionné).

### F3 — Rafraîchissement des identités sur MySQL

**Risque à reproduire, pas une panne déclarée reproduite par cet audit.** Le correctif du rapprochement évite le rafraîchissement des montants immuables, mais `MissionAccess::identities()` conserve un `refresh()` du workspace. La représentation DECIMAL et les objets immuables ont déjà posé problème dans le parcours comptable. Vérifier le parcours Missions complet, notifications comprises, sur MySQL. L’activité Temporal vide bien l’identity map entre activités ; cela ne prouve pas tous les appels internes à une activité.

Preuves : [MissionAccess.php](../../src/AgentWork/Application/MissionAccess.php#L27), [CreditCount.php](../../src/Billing/Domain/ValueObjects/CreditCount.php#L16), [MissionActivity.php](../../src/AgentWork/Infrastructure/Temporal/MissionActivity.php).

## 2. Privacy et conservation — compléter les mécanismes

### P1 — Archives comptables sans échéance autonome

**Confirmé.** L’archive conserve les références financières, mais ne copie ni politique de conservation ni date d’échéance. Le nettoyage de la mission peut supprimer les tâches qui lui étaient rattachées. La tâche de conservation existante charge son parent mission et ne constitue pas un ordonnanceur autonome des archives.

Sortie : conserver la politique comptable applicable, programmer l’échéance de l’archive, vérifier les obligations de conservation et garder un état de suppression reprenable. Ne pas inventer de durée commerciale.

Preuves : [MissionAccountingArchive.php](../../src/AgentWork/Application/MissionAccountingArchive.php#L10), [MissionRetention.php](../../src/AgentWork/Application/MissionRetention.php#L31), [AgentsPrivacyErasureAdapter.php](../../src/AgentWork/Infrastructure/Privacy/AgentsPrivacyErasureAdapter.php).

### P2 — Politiques administrables, inventaire et fichiers

**Partiel.** La résolution plateforme/offre/espace et les tâches distinctes existent. Il manque le parcours graphique de configuration/versionnement et de résolution des anciennes missions bloquées sans politique. L’index couvre déjà propriétaires, délégants et provenance SharePoint : ne pas le reconstruire. Il faut compléter et vérifier systématiquement les métadonnées personnelles, notamment justificatifs, corrections, imports et références historiques.

Le nettoyage des documents vérifie les références de fichiers puis supprime les octets ; la course avec un nouveau référencement et la collecte ultérieure des orphelins restent à traiter et tester.

Preuves : [MissionStore.php](../../src/AgentWork/Infrastructure/Persistence/MissionStore.php#L164), [MissionRetentionRules.php](../../src/AgentWork/Application/MissionRetentionRules.php), [MissionDocumentCleanup.php](../../src/AgentWork/Application/MissionDocumentCleanup.php), [administration](../../resources/assets/js/admin/missions.js).

## 3. Expérience utilisateur — fonctions encore absentes ou partielles

- **Fichiers trop volumineux : confirmé.** Le contrôle refuse et affiche « Découpez-le ou sélectionnez un extrait ». Ce n’est pas le parcours d’extraction/découpage avec prévisualisation et consentement prévu. À construire en réutilisant les services documentaires.
- **Sous-agents et chronologie : partiel.** L’historique est paginé, mais le runner conserve principalement nom/statut des sous-agents et leurs consommations. Le fil ignore leurs fragments en direct ; les résultats délégués complets restent à intégrer avec contrôle d’accès.
- **Transferts et reprise après rechargement : partiel.** Un callback de progression existe pour l’import local ; les clés de ces imports reposent sur un `WeakMap` en mémoire. Cela ne démontre ni reprise durable après rechargement ni progression fournisseur. La réponse Files API perdue a un rapprochement, à conserver et compléter.
- **Ergonomie : preuve incomplète.** Les composants partagés et une mission authentifiée mobile sont vérifiés. Il reste clavier/focus, longues conversations, erreurs et révocations pendant transfert ou approbation avec deux membres et deux entreprises.

Preuves : [MissionInputs.php](../../src/AgentWork/Application/MissionInputs.php#L25), `mission-preparation.js` (absent de ce dépôt), [missions.js](../../resources/assets/js/app/missions.js#L180), [MissionRunner.php](../../src/AgentWork/Application/MissionRunner.php#L230), [vue Missions](../../resources/views/templates/app/missions.twig#L49), tests authentifiés (`tests/e2e/missions-authenticated.spec.ts`, absent de ce dépôt).

## 4. Administration — éviter de confondre service disponible et parcours fini

- **Microsoft : serveur déjà raccordé.** `ConnectionGrants` délègue à `MicrosoftDelegations` lorsque `provider=microsoft`. Le formulaire actuel envoie une connexion Composio sans ce choix ni le binding Microsoft. Compléter formulaire, comptes compatibles, actions, périmètre, expiration et révocation ; réutiliser le service.
- **Catalogue des exécutables : partiel.** Publication immuable des profils et preuves de combinaison existent. La saisie reste un JSON ; le catalogue versionné et sélectionnable des environnements, skills, plugins et dépendances n’est pas un parcours achevé.
- **Vaults : partiel.** Création, récupération après réponse perdue et mise à jour d’identifiant existent dans `ensure()`. Il manque le cycle administrable complet et la coordination d’une rotation/révocation avec une session active.

Preuves : [ConnectionGrants.php](../../src/AgentWork/Application/ConnectionGrants.php#L21), [formulaire délégation](../../resources/assets/js/app/missions.js#L290), [profil JSON](../../resources/views/templates/admin/settings/missions.twig#L73), [MissionVault.php](../../src/AgentWork/Application/MissionVault.php#L11), [routes administration](../../src/Presentation/RequestHandlers/Admin/Api/MissionAdministrationRequestHandler.php#L14).

Les contrats fournisseur devront être revérifiés dans la documentation officielle lors de la finalisation des adaptateurs. Cet audit local ne requalifie aucune capacité OpenAI.

## 5. Automatismes et exploitation

- **Notifications : risque de réponse perdue à traiter.** Le mail est envoyé avant sauvegarde de l’état `done`. Un crash entre les deux peut provoquer un nouvel envoi ; un Message-ID stable ne prouve pas une déduplication par le transport. Définir et vérifier le traitement de cette issue incertaine et des notifications devenues obsolètes.
- **Événements SharePoint : validation intégrée manquante.** Les mécanismes de provenance, déduplication et décision opérateur existent ; couvrir les reprises après perte d’accusé et les boucles avec le service de synchronisation.
- **Temporal : preuve locale manquante.** Le banc authentifié appelle un processus PHP avec fournisseur simulé. Il ne prouve pas reprise/retry/continue-as-new du workflow dans un serveur Temporal. Docker permet désormais de préparer ce banc local sans attendre le VPS.
- **Suivi de plusieurs missions : à mesurer.** Le collecteur traite les sessions séquentiellement, avec un flux borné par session. Vérifier sa répartition entre workers et les lacunes en concurrence ; ne pas extrapoler le succès d’une mission au parc de 1 000 comptes.
- **Sauvegarde MySQL : développement/procédure et exercice manquants.** Le bundle disponible utilise SQLite. Préparer et exercer la restauration conjointe MySQL/fichiers privés ainsi que le stockage S3 isolé.
- **Supervision : partielle.** Métriques OTLP et sonde existent ; terminer alertes, incidents opérateur et vérification de leur déclenchement. Les seuils réels restent à fixer puis mesurer.

Preuves : [MissionNotifications.php](../../src/AgentWork/Application/MissionNotifications.php#L28), [MissionWorkflow.php](../../src/AgentWork/Infrastructure/Temporal/MissionWorkflow.php), [collecteur](../../src/AgentWork/Infrastructure/Commands/CollectMissionEventsCommand.php), [MissionBackupBundle.php](../../src/AgentWork/Infrastructure/Backup/MissionBackupBundle.php#L6), [procédures locales](local-operations.md).

## 6. Ce qui est déjà prouvé et ce qui viendra en recette

Rapports relus : PHP **2 778 tests, 44 079 assertions, 2 ignorés** ; MySQL **8.4.11** avec cinq contrôles Billing et deux scénarios de concurrence ; navigateur **2 publics et 10 authentifiés**, dont trois scénarios Missions. Ces rapports ne démontrent pas toute la matrice SaaS ni des appels OpenAI réels. Aucun test n’a été relancé pour cet audit.

Avant la recette réelle : fermer les constats fonctionnels ci-dessus, ajouter les reproductions financières et les contrôles SaaS manquants, exercer Temporal/stockage localement, puis rejouer PHP, JavaScript, analyse statique, compilation, contrats et migrations sur le même code final. Justifier les tests ignorés et réconcilier les formulations historiques contradictoires du suivi de clôture.

En recette seulement : accès réels au compte, modèles/capacités/tarifs disponibles, outils Microsoft/Composio et sous-agents MCP réels, pannes fournisseur, coûts, latence des files, concurrence et taux de reprise. Provisionnement et qualification production ensuite, avec politiques de conservation et seuils validés. Aucun accès VPS ni budget payant n’est nécessaire pour réaliser les développements encore ouverts.

**Ordre recommandé :** finance et reprise → conservation/effacement → conversation/fichiers → administration → automatismes et exploitation → campagne locale finale → recette réelle. Conserver en permanence arrêt, rapprochement et nettoyage lorsque les nouveaux départs sont désactivés.
