# Plan de développement complet

> Le mode hébergé Agents API décidé ensuite est suivi dans [docs/agents-api](../agents-api/README.md). Le dimensionnement Hostinger KVM 1 de recette et les conditions d'ouverture y sont consignés. Le présent document conserve l'historique du projet App Server ; ses choix de runner et d'exclusion du multi-agent ne s'appliquent pas au module AgentWork.

Le périmètre cible est celui de [decision-memo.md](decision-memo.md). Les lots sont des étapes de construction et de qualification d'une release exploitable, pas un pilote. Les nouvelles APIs/services sont proposés, pas déjà disponibles. Aucun calendrier en semaines n'est avancé sans capacité d'équipe, hébergement, charge cible et résolution U01/U03.

Chaque ticket devra contenir responsable nommé, fichiers impactés, migration, critères de recette, preuve attachée et risque de rollback. Effort relatif de comparaison : S = modification localisée ; M = plusieurs couches ; L = composant complet ; XL = plusieurs composants avec qualification distribuée. Ce n'est pas une estimation de jours ni une promesse.

## Lecture du plan révisé : ce que nous construisons une fois

Orientation acceptée : [ADR 002](adrs/002-shared-engine-capabilities.md). Les lots D00–D10 livrent une plateforme commune, pas une série d'agents AX. Aucune extension multi-agent dans ce périmètre.

| Couche | Livraison | Lots |
|---|---|---|
| Exécution commune | Tâches, moteur Codex, isolation, historique, reprise et annulation | D01–D03 |
| Contrôles communs | Droits, crédits, validation des actions, traces et révocation | D04–D06 |
| Capacités configurables | Catalogue, skills, templates, paramètres, dépendances et versions | D01, D05, D07 |
| Expérience commune | Conversations, tâches, livrables, questions et administration | D08 |
| Exploitation complète | Qualification, sauvegardes, observabilité et support | D09–D10 |

Configurer une méthode ou un template ne demande pas un nouvel agent. Ajouter un fournisseur, un calcul financier ou une transition métier absente reste un développement testé. Le socle ne comprend pas un moteur no-code universel ni une reconstruction de CRM/comptabilité/SIRH.

## Ordre concret de démarrage

1. Inventorier les services Avatawork et les interfaces de l'app vidéo annoncée par la doctrine ; désigner le système faisant foi pour chaque objet afin d'éviter les doublons. L'accès à cette application reste à obtenir si elle est hors dépôt.
2. D01 : définir tâches, capacités et manifests, contrats et relations d'accès. D00 continue en parallèle ; essais payants différés jusqu'à budget disponible et autorisé.
3. D02–D06 : intégrer le moteur et ses contrôles sur ces contrats. Qualification sur environnement séparé adapté ; Hostinger mutualisé non présumé compatible, VPS envisageable mais non choisi/dimensionné.
4. D07–D08 : publier les premières compétences et les parcours ; D09–D10 restent requis avant production. Le séquençage ne réduit pas les critères de livraison.

## Dépendances techniques

```mermaid
flowchart LR
    D00[Support et contrats] --> D02[Adaptateur Codex]
    D01[Domaine et migrations] --> D03[Orchestration]
    D01 --> D04[Crédits]
    D01 --> D05[Contexte et outils]
    D02 --> D03
    D02 --> D04
    D03 --> D06[Interactions et actions]
    D05 --> D06
    D05 --> D07[Livrables et compétences]
    D03 --> D08[Expérience utilisateur]
    D06 --> D08
    D07 --> D08
    D04 --> D09[Qualification complète]
    D08 --> D09
    D09 --> D10[Exploitation et livraison]
```

Le développement de D01 et des contrôles métier peut avancer pendant la clarification fournisseur. D00 conditionne toute affirmation de support, et D09/D10 conditionnent l'ouverture réelle.

## D00 — Contrats fournisseur et plateforme · responsable Architecture/Plateforme · L

- **D00.1** Obtenir la portée précise du support App Server pour une intégration SaaS API-key-only, stdio, Linux, version déterminée. Conserver la réponse primaire ou la nouvelle documentation. E01 reste bloquant tant que sa portée n'est pas résolue ; un test réussi ne remplace pas ce point.
- **D00.2** Choisir version/runtime et environnement qualifiés ; figer hash, schéma, dépendances, politique de mise à jour. L'installation locale observée sert de preuve, pas de version production imposée.
- **D00.3** Établir les capacités effectivement accessibles à la clé API et les conditions de traitement des données/endpoints/outils utilisés. Confirmer les conditions applicables au service client Avatawork.
- **D00.4** Fixer volumétrie, concurrence par entreprise/globale, stockage, SLO, délais d'attente, RTO/RPO et capacité d'exploitation. Mesurer les ressources du runtime dans l'environnement cible.

**Fin :** U01/U02/U04/U05/U06 renseignées, manifests versionnés et décision de moteur traçable. Si le choix doit changer, conserver le contrat métier, ouvrir ADR et recueillir la décision produit ; aucun remplacement silencieux.

## D01 — Domaine AgentWork et migrations · Backend · L

- **D01.1** Implémenter tâches, tentatives, commandes, interactions, opérations et artefacts selon [architecture](architecture.md). Définir les transitions et erreurs autorisées.
- **D01.2** Migrations MySQL/SQLite additives ; index de workspace, versions et contraintes d'unicité ; validation des relations inter-tenant.
- **D01.3** Port `AgentEngine`, ressources/API publiques versionnées, outbox transactionnelle et contrats privés du runner.
- **D01.4** Intégrer WorkFolder/Conversation sans transformer toutes les générations existantes en tâches. Lire/écrire via services métier et audit d'autorisations ; éviter d'instancier artificiellement un message pour contourner `ToolCollection`.
- **D01.5** Auditer PromptKit et l'existant avant ajout des références de capacité, version, activation workspace et manifeste immuable ; séparer état tâche IA et état projet métier. Nommer l'autorité de chaque objet partagé avec l'app vidéo.

**Fin :** création/rejeu/conflit cohérents, deux entreprises isolées, une commande ne débite ni ne démarre deux fois, tests MySQL de concurrence. Aucun appel fournisseur dans une transaction SQL.

## D02 — Runner et adaptateur Codex · Runtime/Plateforme · XL

- **D02.1** Service TypeScript séparé, parsing JSONL borné, reconnexion privée, timeout des commandes, supervision des processus et stderr filtré. Versions verrouillées et schéma généré de cette version.
- **D02.2** Handshake/auth API/threads/tours/events/interrupt/steer/read/fork via allowlist. Traitement explicite des méthodes/champs non admis.
- **D02.3** Allocation isolée par tâche, secrets non accessibles aux commandes, réseau restreint, limites OS, `CODEX_HOME` séparé, export/restauration d'état sans credential.
- **D02.4** Journal de commandes/événements, leases et fencing ; aucune résurrection d'un worker remplacé. Vérifier toutes les sorties enfants lors d'un arrêt.

**Fin :** suite de contrats API-key-only réelle, erreurs réseau/JSON/troncature, nettoyage démontré, aucun accès inter-allocation, aucune exposition du RPC brut. Défaillance d'isolation = échec de release.

## D03 — Exécution durable et reprise · Backend/Plateforme · XL

- **D03.1** Workflow Temporal AgentWork séparé de Watch ; lancement idempotent à partir de l'outbox.
- **D03.2** Un `start` runner redélivré consulte la tentative existante ; pas d'activité Temporal qui relance automatiquement un tour facturable.
- **D03.3** États d'exécution inconnue et réconciliation ; gestion du crash avant/après acquittement fournisseur et avant/après persistance locale.
- **D03.4** Annulation, durée maximale, attente d'une décision, arrêt de l'allocation, récupération des sorties partielles et tentatives bloquées.
- **D03.5** Journal événementiel client avec curseur durable, lecture paginée/flux et snapshot de secours ; la déconnexion du navigateur reste sans effet sur l'exécution.

**Fin :** matrice de pannes V04 passée, fermeture navigateur et redémarrage runner sans doublon d'action. Une ambiguïté est visible et ne se transforme pas en succès fictif.

## D04 — Crédits et admission économique · Backend/Finance · XL

- **D04.1** Ledger technique par tentative et composant de coût, prix versionnés, quantités décimales ; refuser modèle/tarif inconnu.
- **D04.2** Admission atomique par tâche/workspace/global avec réservation ; plafonds client et fournisseur séparés, règles de régularisation et de remboursement.
- **D04.3** Cycle d'expiration AgentWork : aucune libération prématurée pendant attente/reprise, aucun prélèvement estimé silencieux non approuvé. Modifier le cron uniquement avec une règle explicite par propriétaire de réservation ; préserver les contrats actuels.
- **D04.4** Compteurs incrémentaux et cumulatifs sans double addition ; cache/raisonnement/tier/compaction/outils ; rapprochement des consommations interrompues et coûts externes.
- **D04.5** Qualifier la capacité d'arrêter ou borner la dépense fournisseur. Définir l'exposition maximale et le montant absorbé par Avatawork ; si non bornable, fermer la capacité correspondante jusqu'à décision documentée.

**Fin :** plafond facturé client jamais dépassé dans les tests, solde correct sous concurrence, aucune quantité manquante assimilée à zéro ; U03 résolue. Voir [billing](billing.md).

## D05 — Contexte et outils contrôlés · Backend/Sécurité · L

- **D05.1** Serveur MCP Avatawork avec version/transport définis, schémas, identité de tâche, limites de taille/durée et révocation. Requête anonyme toujours refusée.
- **D05.2** Adaptateurs de lecture projet/RAG/documents sous `AiContextAccessService` et règles métier ; tests des références croisées et de révocation.
- **D05.3** Préparation des fichiers et des sources, sélection du contexte, snapshots, budgets de contexte, pas d'import automatique d'instructions depuis les fichiers.
- **D05.4** Catalogue explicite des outils autorisés par offre, entreprise et profil ; aucun assemblage arbitraire de scripts/plugins.
- **D05.5** Résoudre les dépendances d'une capacité et l'intersection des permissions côté serveur. Dépendance requise indisponible = démarrage refusé ; dégradation facultative explicite seulement. Tester plusieurs capacités dans une tâche sans élargissement de droits.

**Fin :** injection indirecte incapable d'élargir les droits dans les cas adversariaux ; serveur refusant un scope incorrect ; sources traçables.

## D06 — Questions, validations et connexions · Backend/UX/Sécurité · L

- **D06.1** Questions persistantes, réponse versionnée et reprise par nouveau tour ; gestion attente/expiration/annulation.
- **D06.2** Approbation externe `prepare → approve → execute`, contrôle du décideur et empreinte des paramètres ; idempotence et rapprochement.
- **D06.3** Connexions par utilisateur ou entreprise, coffre, rotation/révocation et catalogue de capacités réellement qualifiées ; ne pas utiliser `plugin/install` en production.
- **D06.4** Définir des interfaces indépendantes des fournisseurs, puis auditer/réutiliser les adaptateurs Microsoft pertinents pour AX. Chaque service reçoit une fiche E2E distincte avant activation ; Microsoft n'est pas obligatoire. Définir les connexions livrées selon les besoins et preuves, sans multiplier préventivement les adaptateurs.

**Fin :** refus/expiration/modification de cible empêchent l'action ; authentification OpenAI et service tiers séparées ; retrait d'un utilisateur effectif au prochain accès.

## D07 — Livrables et compétences métier · Backend/Frontend · L

- **D07.1** Brancher la génération structurée sur les renderers et modèles existants ; fichiers privés versionnés, manifeste et provenance.
- **D07.2** Aperçu sécurisé, téléchargement/export, nouvelle version après révision ; contrôle des conflits avec un éditeur humain.
- **D07.3** Skills métier versionnées, liées à PromptKit, testées sur cas de référence ; ressources exécutables uniquement issues d'un build revu.
- **D07.4** Variation de tâche/historique/export sans duplicata de publication externe ; réutilisation des décisions autorisées uniquement.
- **D07.5** Catalogue de capacités : brouillon, qualification, publication, activation par workspace, retrait et rollback. Versions immuables ; paramètres typés, propriétaire, dépendances et cas de référence obligatoires. Une révocation de sécurité prime sur le manifeste d'une tâche en attente.
- **D07.6** Préparer cinq compétences AX : analyse de brief, synthèse, compte rendu, préparation de livrable et contrôle qualité. Réutiliser celles déjà couvertes par PromptKit après audit ; nouvelles méthodes = configuration contrôlée, aucun processus métier distinct par skill.

**Fin :** DOCX/XLSX/PPTX/HTML livrés selon leur contrat propre, QA visuelle et déterministe, aucune sortie brute déclarée valide sans contrôle.

## D08 — Expérience utilisateur complète · Frontend/Produit · L

- **D08.1** Création depuis dossier/chat, références visibles, profil métier, budget et information sur le travail en arrière-plan.
- **D08.2** Centre de tâches, progression factuelle, questions, validation de la cible/contenu, annulation et reprise ; distinguer « demandé » et « effectué ».
- **D08.3** Streaming reconnectable, erreurs utiles, résultats partiels, coût en attente de rapprochement, variantes et archivage.
- **D08.4** Notifications seulement sur fin/action requise/échec utile ; préférences et liens privés. Responsive et accessibilité clavier/lecteur d'écran.
- **D08.5** Administration budgets/concurrence/capacités/connexions/santé ; désactivation explicite d'une capacité indisponible, aucun bouton simulant une fonction absente.
- **D08.6** Présenter les capacités comme actions métier dans un parcours commun. Afficher disponibilité et prérequis, gérer les versions depuis l'administration, et proposer une clarification lorsque la sélection d'une méthode est ambiguë. Ne pas obliger l'utilisateur à choisir un « agent » avant de travailler.

**Fin :** parcours E2E exécutés sous deux comptes/entreprises, en mobile et après reconnexion ; le chat existant reste fonctionnel.

## D09 — Qualification de release · QA/Sécurité/Finance · XL

Exécuter toute la [matrice de validation](validation-plan.md), dont MySQL réel, sandbox Linux réelle, interruptions, révocations, estimation/consommation réelle, charge, restauration, revue indépendante et formats de sortie. Cas normaux et adversariaux sur mêmes versions. Fixer les seuils de qualité/latence/coût avant les mesures ; pas de seuil inventé à partir du résultat obtenu.

**Fin :** rapport reproductible, anomalies bloquantes corrigées, risques résiduels acceptés, contrôles de régression requis passés. Mocks seuls insuffisants pour les frontières fournisseur, OAuth et OS.

## D10 — Exploitation et livraison · Plateforme/Produit · L

Service supervisé, secrets gérés, alertes, dashboard d'usage, runbooks, sauvegarde/restauration, procédures de support et purge, arrêt global/par entreprise, image précédente disponible. Déploiement progressif d'une release complète pour limiter l'impact technique ; aucun périmètre produit provisoire ni remplacement de la qualification par un pilote.

**Fin :** [gate production](go-no-go.md) satisfait, rollback exercé, documentation utilisateur/admin à jour, propriétaires nommés. Mise en production uniquement sur demande explicite, depuis code versionné/poussé selon les règles du dépôt.

## Capacités métier après ou avec le socle

| Besoin Agence X | Configuration réutilisable | Extension nécessaire si absente | Critère de recette |
|---|---|---|---|
| Brain documentaire | Méthode de réponse sourcée, périmètres de sources | Recherche/extraction et droits des sources | Sources vérifiables, refus si preuve absente, pas de fuite |
| Flow intake et suivi | Formulaires supportés, checklists et validateurs | Services de projet, transitions et notifications ; raccorder l'app existante | État persisté par le service métier, validation tracée |
| Revenue devis | Templates, règles paramétrables, présentation | Calcul déterministe et adaptateur comptable si requis | Montants exacts, approbation de version et refus d'envoi sans accord |
| Social et reporting | Méthodes de rédaction, calendrier et rapports | API sociale et statistiques, préparation/validation/publication | Aucune publication de version non approuvée |
| Studio/Creator | Méthodes et modèles de dossier | Raccordement app vidéo/talents/droits | Pas de second annuaire ou workflow contradictoire |

Ces capacités ne sont pas automatiquement toutes incluses dans la release du socle : chacune reçoit des tickets d'extension et sa recette avant activation. Les cinq compétences transverses D07.6 constituent le premier contenu métier du socle ; livrer le portefeuille AX complet exige les extensions ci-dessus. L'Agence X ne bénéficie d'aucune exception aux contrôles SaaS. Les packs réutilisables ne contiennent ni données clients ni secrets.

## Dette explicitement évitée — règles de réalisation

Pas de contrôleur PHP qui attend tout Codex ; pas de gros fichier `chat.js` enrichi de logique fournisseur ; pas de deuxième ledger ; pas de copies d'ACL ; pas de snapshot sans version ; pas de méthode expérimentale masquée derrière un bouton ; pas de retry généralisé sur les effets ; pas de catalogue plugin déclaré universel ; pas de migration destructive pour faciliter un rollback.
