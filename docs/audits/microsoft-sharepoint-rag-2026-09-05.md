# Audit et fiabilisation Microsoft, SharePoint et AX BRAIN

Date : 5 septembre 2026. Branche : `codex/implement-pinecone-rag`.

## Décision de livraison

**Validation technique locale renforcée ; mise en production non encore validée.** Des défauts fonctionnels, de sécurité et de reprise ont été reproduits et corrigés. Le service Pinecone a été exercé réellement avec un document synthétique et nettoyage confirmé. L’accès Microsoft Graph aux bibliothèques et à leurs dossiers a été vérifié en lecture avec la session locale de test.

Le parcours délégué SharePoint vers l’outil AX BRAIN est maintenant validé réellement sur un fichier synthétique, avec citation exacte. Il reste à prouver le tenant neuf, le worker Service, la réponse finale du Chat, les droits de deux utilisateurs et la révocation effective. Les preuves manquantes sont explicites ci-dessous. Aucun déploiement de production n’a été effectué.

## Parcours produit attendu

1. **Connexion au SaaS.** L’utilisateur peut se connecter avec Microsoft ou sa méthode habituelle. L’identité Microsoft utilise le tenant et l’identifiant immuable de l’utilisateur. Une adresse identique ne fusionne pas automatiquement deux comptes.
2. **Organisation Microsoft.** Le propriétaire relie l’organisation à son espace Avatawork ; les consentements et les autorisations de site sont distincts de sa simple connexion au SaaS.
3. **Service de connaissances.** L’administrateur configure Pinecone, la région, les fonctions autorisées, le scanner et les workers. Le propriétaire active les connaissances pour son espace selon son forfait.
4. **Périmètre documentaire.** Le propriétaire choisit explicitement une bibliothèque entière ou un dossier SharePoint avec ses descendants, puis le dossier d’organisation Avatawork. Ce rangement n’accorde aucun droit Microsoft supplémentaire.
5. **Préparation.** La synchronisation découvre les fichiers par lots, les télécharge en quarantaine, les scanne, extrait leur texte, vérifie encore leur version et leur périmètre, puis les soumet à Pinecone. « Importé », « indexé » et « disponible pour cet utilisateur » sont trois états différents.
6. **Accès personnel.** Chaque membre relie son propre compte Microsoft ; les permissions effectives sur les documents sont vérifiées. Un résultat indéterminé ou une panne ne donne pas accès au contenu.
7. **Recherche AX BRAIN.** Le Chat utilise uniquement les documents autorisés, les modèles explicitement approuvés et des références validées. Sans connaissance utilisable, l’interface explique la prochaine action ; le Chat général reste distinct.
8. **Vie des documents.** Modifications, suppressions, révocations et reprises après panne doivent préserver le périmètre et empêcher une ancienne opération de republier une version obsolète.

## Corrections principales

| Domaine | Défaut et résultat de la correction |
| --- | --- |
| Microsoft OAuth | Transaction d’onboarding liée à l’utilisateur et à la session d’origine ; recontrôle de l’appartenance à l’espace au callback ; scopes vérifiés avant persistance ; transaction consommée même après annulation/erreur. |
| Identité | Les attributs Microsoft `email`/`preferred_username` ne prouvent pas seuls la vérification d’adresse. L’identité stable tenant/utilisateur prévaut et le flux de vérification habituel reste applicable. |
| Jetons Graph | Traitement opaque du jeton d’accès, garde tenant/application/révocation dans le cache, normalisation et validation des scopes consentis. |
| Retours utilisateur | Le membre revient au Chat après consentement, le propriétaire à la configuration. Retrait/ajout de Microsoft : expiration des cinq minutes, dernière méthode, sécurité et panne sont distinguées ; aide persistante et action explicite de reconnexion. Messages bornés pour annulation, mauvais tenant ou reconnexion ; aucune erreur fournisseur arbitraire affichée. |
| Sélection SharePoint | Choix explicite bibliothèque/dossier, navigation avec fil d’Ariane et pagination, aperçu, reprise du binding exact. Erreur réseau distincte d’une configuration absente ; bouton Réessayer et attente bornée. |
| Navigation Graph | Une racine de bibliothèque non enregistrée ou un alias `root` est résolu via Microsoft avant navigation. Le dossier configuré reste une limite d’accès ; il ne peut pas être remplacé implicitement par toute la bibliothèque. |
| Synchronisation | Continuations conservées au budget exact et en milieu de page ; reprise après quota plein ou 429 sans perdre les éléments déjà parcourus. Une absence dans un snapshot est confirmée par Graph avant invalidation. |
| Annulation et récupération | Provenance de tentative liée avant le réseau, contrôle du numéro de tentative sous verrou court à chaque étape/publication/erreur, invalidation locale exacte après annulation ou récupération ; une ancienne tentative ne peut pas écraser la nouvelle. Aucun DELETE compensatoire aveugle sur un identifiant provider partagé entre versions. |
| Imports | Quotas Doctrine corrigés pour UUID binaires ; réservation et claim sérialisent les versions d’un même item. Recontrôle des états après téléchargement/scan/extraction et de l’eTag immédiatement avant ingestion. |
| Scanner | Exécution sans interpolation shell, sortie non conservée, timeout de 120 secondes. Fichier infecté refusé définitivement ; scanner absent, en erreur ou bloqué : panne réessayable, aucune indexation. |
| Workers | POST de synchronisation court et travail mis en queue ; récupération des sources en action requise ; correction du retour Temporal vers cron ; états durables rafraîchis et absence de heartbeat réellement distinguée d’une progression récente. |
| Pinecone | Premier upload attend la disponibilité réelle de l’assistant. Correction du contrat API opérations/métadonnées ; circuit ouvert récupérable et commande de vérification sans ingestion. |
| Cycle documentaire RAG | Une autorité d’opération active empêche une réponse tardive de réactiver un document supprimé/remplacé. Réindexation et suppression idempotente réparées ; récupération bornée des opérations abandonnées. |
| Modèle réellement exécuté | Le modèle vide de la conversation empêchait AX BRAIN de fonctionner avec une liste approuvée. Le plugin reçoit désormais le modèle effectif depuis la boucle du fournisseur et refuse les appels sans contexte fiable. La découverte des outils et leurs instructions utilisent également ce modèle lors d’une régénération. Une conversation contenant un historique AX BRAIN ne peut pas passer à un modèle non approuvé ; le titrage automatique respecte la même politique. |
| Validation des réponses | Une recherche sans source, malformée ou interrompue aboutit à une abstention. Les textes sont retenus avant validation, y compris avant le premier appel AX BRAIN lorsque l’outil est disponible ; snapshots intermédiaires et raisonnement ne publient pas la réponse non validée. Les recherches multiples partagent des identifiants de citation cohérents. Les payloads historiques AX BRAIN sont masqués à la sortie de l’API. |
| Modèles approuvés | Les environnements `prod`/`production` et ceux non explicitement locaux refusent une liste de modèles vide ; configuration dotenv effectivement prise en compte. |
| Révocation des membres | Suppression des caches d’accès corrigée pour les UUID binaires ; test SQLite isolant le membre et son workspace. |
| Autorisations RAG | Contrôles de workspace, source, site, bibliothèque, provenance, classification et droits Microsoft avant sélection du contenu. Compteurs fondés sur les documents réellement autorisés pour l’utilisateur. |
| Maintenance | Pages de 20 connexions Microsoft et 50 espaces RAG avec curseurs persistants ; reprise après redémarrage et rotation au-delà de la première page. Les opérations réessayées ne monopolisent plus le début de la queue. |
| Fraîcheur de restitution | Chaque extrait revalide le dossier exact et l’eTag courant avec Microsoft ; déplacement ou version non confirmée bloque la restitution sans modifier la provenance commune. |
| Purge différée | Suppression durant coupure globale : intention durable, exclusion locale immédiate, reprise idempotente après réactivation globale et de l’espace. Une purge entreprise dépassant la capacité explicite refuse avant tout effacement. |
| Usage et départ membre | Agrégats d’usage et transfert des ressources réparés pour UUID binaires ; preuves d’isolation par workspace sur SQLite. |
| Capacité | Au-delà de 1 000 documents prêts, refus explicite avec action d’administration ; aucun résultat partiel silencieux présenté comme recherche exhaustive. |
| Expérience | Quatre étapes visibles : Microsoft, service, documents, accès personnels. La connexion personnelle reste accessible pendant une panne du service ou la préparation des documents, sans débloquer la recherche. Nettoyage des requêtes/timers, timeouts, protection contre réponses d’un ancien espace, réessais bornés. Les erreurs ne deviennent plus des listes vides trompeuses. |
| Distribution AX BRAIN | La copie installée était distincte du package versionné. Correction des deux copies localement et test de divergence ; le package doit être réinstallé au déploiement. |

Le détail des scénarios SharePoint est dans [l’audit backend SharePoint](sharepoint-backend-2026-09-05.md). Le [contrat de maintenance et d’accès RAG](../pinecone-rag/MAINTENANCE-AND-ACCESS-CONTRACT.md) décrit pagination, fraîcheur, coupures et purges.

## Preuves réalisées

Les traces sont conservées localement dans `var/reports/microsoft-rag-audit/`, sans contenu documentaire ni jeton dans les résultats synthétiques. Ce dossier est ignoré par Git.

| Preuve | Portée et résultat |
| --- | --- |
| PHPUnit, état initial | 2 162 tests ; 5 erreurs, 2 échecs, 2 tests ignorés. Les défaillances de fixtures dépendant d’un registre local chiffré et la dérive OpenAPI ont été corrigées. |
| PHPUnit, validation consolidée | 2 366 tests, 41 921 assertions, aucun échec/erreur ; 2 tests ignorés sur Windows (permissions POSIX et symlinks). Journaux `phpunit-release.log` et JUnit associé. |
| Vitest | 404 tests, 45 fichiers, PASS ; journal `vitest-release.log`. Tests des états, timeout/réessai, changement d’espace et choix de dossier. |
| Build | Build Vite PASS (11,53 s), catalogues de traduction validés ; journal `build-release.log`. Avertissement non bloquant de taille de certains bundles conservé. |
| Analyse statique | PHPStan sans erreur sur les fichiers PHP modifiés, notamment Microsoft, RAG, SSO, flux Chat, fournisseurs et package AX BRAIN ; journal `phpstan-release.log`. |
| Migrations | Création SQLite fraîche et upgrade SQLite vérifiés ; migration `46000` appliquée uniquement au MySQL local, après sauvegarde ciblée des documents RAG et versions de migrations. |
| Pinecone, lecture | `PINECONE_CONNECTION_VERIFIED` avec les credentials locaux configurés. Aucun document réimporté. |
| Pinecone, vrai cycle synthétique | Création d’un assistant isolé en EU, upload synthétique, recherche du marqueur, suppression du fichier puis de l’assistant : PASS. `provider-smoke-after-fix.log`. Le premier essai avait reproduit `Assistant not ready`, corrigé puis rejoué. |
| Microsoft Graph, lecture réelle | Organisation/bibliothèque sélectionnée accessible ; racine retournée ; navigation dans les dossiers testée. Aucun contenu métier téléchargé ni nouvelle ingestion des documents historiques. |
| Documents historiques | Trois documents marqués prêts ont été échantillonnés : GET direct Microsoft sur leur item retourne 404. La racine du binding est correcte ; aucune correction aveugle ou suppression n’a été effectuée. Ce constat peut correspondre à des fixtures historiques ou à des éléments supprimés ; il ne prouve pas la validité des autres documents. |
| SharePoint → AX BRAIN, exécution réelle | PASS sur le TXT synthétique déposé par l’utilisateur : 537 octets identiques, téléchargement Graph délégué, scanner réel, extraction, indexation Pinecone READY, puis appel du plugin AX BRAIN. Un passage, une citation vers la bonne provenance, code attendu retrouvé, aucun autre contenu. `sharepoint-e2e-live.log`. Cette preuve ne comprend pas une génération LLM ni le worker Service automatique. |
| AX BRAIN, modèle effectif réel | Après correction de l’intégration Chat, nouvelle recherche du seul fichier synthétique avec une conversation standard et le modèle effectif explicite : PASS, un passage, une citation, code attendu. `sharepoint-execution-context-live.log`. Aucun LLM appelé. |
| Scanner réel | Binaire configuré, résolution par le conteneur réussie et fichier synthétique sain accepté : `scanner-live.log`. La détection d’un fichier témoin infecté n’a pas été exercée avec le binaire réel. |
| Robustesse scanner | Processus réels de test : gros volumes stdout/stderr, sortie infectée, panne interne, timeout : PASS. Cela vérifie l’orchestration, pas la qualité des signatures antivirus. |
| Évaluation RAG de référence | Jeu synthétique à fournisseur simulé uniquement ; utile pour non-régression. Les scores ne mesurent ni les documents clients, ni la qualité métier de production. |

## État du test avec deux comptes

Le fichier synthétique et ses ressources locales/Pinecone sont conservés uniquement pour terminer le test des droits. Un membre local temporaire a été créé sans privilège administrateur. Le Microsoft initialement relié à ce membre était le même principal que celui du propriétaire. La session temporaire a été reconnectée par le formulaire normal, puis cette liaison a été retirée avec succès dans l’interface. L’état « Not linked » est confirmé par la lecture locale. La page Microsoft « Utiliser un autre compte » est prête et attend la saisie du véritable deuxième compte par l’utilisateur ; aucune identité Graph personnelle n’est encore enregistrée. Ce cas ne constitue donc pas une preuve d’isolation entre deux utilisateurs Microsoft. Le retrait de cette liaison a également révélé un message trompeur : le serveur exige une authentification datant de moins de cinq minutes (403 `reauthentication_required`), mais l’interface présentait tout refus comme l’absence d’une autre méthode de connexion. La protection serveur est conservée ; l’explication et l’action proposée ont été corrigées, testées et reconstruites localement.

Après une indisponibilité du pilote navigateur liée à Windows, le contrôle du navigateur a été rétabli. Vérifications UI réelles réalisées : affichage du motif de réauthentification, bouton de déconnexion, connexion normale par mot de passe du compte temporaire, retrait Microsoft réussi, puis ouverture du choix d’un autre compte Microsoft. La session propriétaire n’est plus authentifiée sur l’autre adresse locale. La réponse finale générée dans le Chat reste à démontrer.

## Conditions restant à démontrer avant ouverture production

| Priorité | Validation manquante | Critère de réussite |
| --- | --- | --- |
| Bloquante | Parcours tenant pilote neuf | Connexion Microsoft initiale, utilisateur existant, annulation/refus, consentement propriétaire puis membre, mauvais tenant et reconnexion expirée ; état final intelligible à chaque étape. |
| Bloquante | Complément au parcours SharePoint → AX BRAIN | Le parcours délégué manuel jusqu’au plugin est PASS. Restent la découverte automatique en mode Service, la réponse finale générée dans le Chat et un cas métier sans réponse pertinente. |
| Bloquante | Deux utilisateurs et révocation réelle | A voit un document autorisé, B ne le voit pas ; changement des permissions Microsoft puis vérification que ni réponse, extrait, titre ou citation ne sont divulgués. Mesurer le délai effectif de révocation et valider sa politique de cache. |
| Bloquante | Cycle complet de modification/suppression | Modification pendant import puis nouvelle version dans la réponse ; suppression/révocation locale immédiatement exclue de la recherche ; disparition distante confirmée, y compris après une panne fournisseur. |
| Bloquante | Infrastructure cible | Workers et planificateur effectifs, scanner et signatures à jour, stockage privé de quarantaine, secrets serveur, droits de site Microsoft au moindre privilège et alertes réellement opérationnelles. |
| Requise | Concurrence et redémarrage | Deux workers/crons sur la base cible, arrêt pendant scan/upload, reprise sans ancienne publication ni double débit ; mesurer aussi l’ancien worker encore vivant après la fenêtre de récupération. |
| Requise | Antivirus réel | Fichier sain, témoin antivirus contrôlé, scanner indisponible et fichier corrompu : aucun contournement, raison exploitable, nettoyage de quarantaine. |
| Requise | Corpus métier et charge | Questions de référence avec citations attendues, cas sans réponse, documents contenant des instructions malveillantes ; objectifs de pertinence, coût et latence approuvés puis mesurés. |
| Si l’écriture est exposée | Écriture SharePoint réelle | Petit fichier, upload en session, conflit de nom et coupure entre morceaux ; état résultat inconnu ne doit pas déclencher une écriture en double. |

La découverte utilise des snapshots `children` et des rafraîchissements, pas le flux delta Graph. Des ajouts concurrents peuvent attendre la passe suivante. La génération par tentative et l’invalidation exacte sont implémentées et testées, y compris annulation pendant upload et retour d’un ancien worker. Une lease distribuée de découverte et l’exécution multi-processus sous charge restent à éprouver/renforcer. Le format actuel d’import est PDF, DOCX, TXT, MD, CSV, JSON et HTML/HTM, jusqu’à 25 MiB ; PPTX/XLSX ne sont pas inclus dans ce périmètre d’ingestion.

## Exploitation et livraison de cette branche

1. Réviser les changements et versionner le lot. Aucun commit, push ou déploiement n’est effectué par cet audit.
2. Sauvegarder la base cible puis appliquer les migrations, dont `46000` (autorité d’opération RAG). Ne pas publier le nouveau code sans son schéma.
3. Installer les dépendances à partir du lock livré : AX BRAIN passe de 0.1.0 à 0.1.1. Le `composer install` local a prouvé la mise à jour de cette seule dépendance et la copie du code corrigé ; journaux `plugin-lock.log` et `plugin-install.log`. L’audit distant des vulnérabilités Composer n’a pas été exécuté (résolution hors réseau).
4. Générer les catalogues avec `npm run assets:locales`, puis reconstruire les assets avec `npm run build` ; redémarrer les workers persistants pour qu’ils chargent le nouveau code.
5. Vérifier Pinecone avec `php bin/console app:rag:verify-connection --workspace=<identifiant-pilote>` (lecture seule). Le lancement de `php cron.php` traite des travaux réels : le réserver au plan d’exploitation du pilote.
6. Ne pas réimporter aveuglément les documents historiques en 404. Refaire le scénario sur un dossier synthétique connu et confirmer le cycle entier avant d’activer les espaces clients.

## Références de contrat

- [Microsoft : jetons d’accès](https://learn.microsoft.com/en-us/entra/identity-platform/access-tokens) : le client traite le jeton d’accès comme opaque.
- [Microsoft : claims de jeton d’identité](https://learn.microsoft.com/en-us/entra/identity-platform/id-token-claims-reference) : identité stable et limites des attributs d’adresse.
- [Microsoft Graph : throttling](https://learn.microsoft.com/en-us/graph/throttling) : traitement des 429 et temporisation.
- [Microsoft Graph : suivi delta](https://learn.microsoft.com/en-us/graph/api/driveitem-delta?view=graph-rest-1.0) : comparaison avec le mécanisme de snapshot actuellement utilisé.
- [Pinecone : Context API 2026-04](https://docs.pinecone.io/reference/api/2026-04/assistant/context_assistant) : contrat de recherche de contexte, contrôles locaux conservés avant restitution.
- [Symfony Process](https://symfony.com/doc/current/components/process.html) : exécution par vecteur d’arguments, timeout et désactivation de la sortie du scanner.

## Complément : collision entre comptes Microsoft (15 h 40 UTC)

La tentative de liaison depuis « Audit Microsoft temporaire » a été refusée car l’identité Microsoft appartient déjà à un autre compte Avatawork. Une lecture locale sans mutation confirme que ce compte est distinct du propriétaire et de son identité Graph, mais n’est pas membre de l’espace pilote. Aucun déplacement d’identité, fusion de comptes ou changement de mot de passe n’a été effectué. L’utilisateur est invité à ouvrir normalement son compte existant avec Microsoft ; le test ACL reste en attente de cette connexion et de son accès légitime à l’espace pilote.

Le refus était masqué : la page de connexion renvoyait l’utilisateur déjà authentifié au tableau de bord en perdant le motif. Le callback distingue désormais `account_already_linked`, la redirection authentifiée conserve un motif borné vers les paramètres du compte, et ces paramètres affichent une explication persistante. Les raisons inconnues ne sont jamais reproduites dans le message. L’annulation du consentement dispose aussi d’un message explicite.

Validation de ce complément : 3 nouveaux tests PHP / 7 assertions réussis ; les 8 tests des méthodes de connexion / 27 assertions restent réussis ; 21 tests JavaScript ciblés réussis (méthodes de connexion et cohérence des assets). Catalogues régénérés (31 langues, 779 clés), build réussi. PHPStan niveau 5 sur les deux handlers, avec découverte des classes de `src`, réussi ; la configuration standard exclut Presentation et ne constitue donc pas une preuve pour ces fichiers. Vérification visuelle du nouveau message après reconstruction encore à faire, afin de ne pas interrompre la connexion en cours de l’utilisateur. Les totaux de la suite complète ci-dessus correspondent au passage précédent, avant ces nouveaux tests.
### Deuxième membre réel connecté et admis (suite)

Connexion UI confirmée avec le compte Microsoft existant de Yves SIENI, espace Personal. Après autorisation explicite de l’utilisateur, admission de ce compte comme membre standard de l’espace pilote local par les méthodes de domaine `invite` puis `acceptInvitation` : contact déjà vérifié, capacité contrôlée, aucun email envoyé, aucun rôle propriétaire ou administrateur ajouté. Preuve locale : `existing-member-admission-proof.json`. L’identité Microsoft demeure distincte de celle du propriétaire Graph. L’autorisation déléguée SharePoint de ce membre et la preuve ACL restent à obtenir.

Le message persistant `account_already_linked` a été vérifié dans l’arbre d’accessibilité du navigateur après reconstruction. Cette vérification utilisait un paramètre de test explicite, sans nouvelle tentative de liaison. Le navigateur a ensuite été remis sur le Chat. Le pilote CUA a perdu son attachement (`Debugger unattached`) pendant la préparation du changement d’espace ; aucune preuve d’accès SharePoint de ce membre n’est déduite de son admission Avatawork.
### Consentement et lecture réelle du deuxième membre : PASS

Le deuxième compte possède maintenant une identité Graph active, des identifiants délégués utilisables et une identité distincte du propriétaire. Le contrôle `--verify-user` a obtenu une nouvelle décision Microsoft `GRAPH_READ_CONFIRMED` / allow ; AX BRAIN a retourné exactement un passage et une citation, tous deux limités au fichier synthétique, avec le code attendu. Cette preuve valide le cas autorisé, pas le refus ni la révocation.

Le Chat affiche `AUTOMATIC_PROCESSING_UNAVAILABLE` : le planificateur est stale (dernier heartbeat observé à 16:59:33 UTC, limite 180 secondes). La tâche Windows « Avatawork Cron » est présente, configurée chaque minute avec PHP local, mais les derniers codes de résultat observés sont 0x80070520 puis 0x800710E0 (requête refusée par l’opérateur ou l’administrateur). Les options batterie et veille ne justifient pas le blocage observé. Aucune fausse mise à jour de heartbeat ni lancement parallèle de cron n’a été fait.

L’utilisateur ne sachant pas modifier les permissions, inspection UI de Manage Access du seul fichier : 14 groupes listés ; aucun changement effectué. L’ouverture de Advanced settings est refusée par SharePoint pour la session Informatique. Un compte habilité à gérer les permissions de ce fichier est nécessaire pour préparer une révocation réelle. Le refus de cette page administrative n’est pas une preuve de refus de lecture du document.
### Suite sans administrateur SharePoint

L’utilisateur confirme ne pas disposer d’un compte propriétaire du site. Le scénario de refus/révocation reste non validé ; aucune modification des permissions du fichier, du dossier ou du site n’a été réalisée.

Pour le cron local, la tâche référence le nom court YvesSIENI tandis que la session courante est une identité AzureAD. Cette ambiguïté est une hypothèse de réparation, non une cause définitivement prouvée. Le script d’installation est corrigé pour utiliser le SID de la session interactive, sans mot de passe ni élévation, et rattraper les lancements manqués. Analyse syntaxique PowerShell et diff-check réussis. La réparation de la tâche existante et son lancement ont été refusés par le contrôle automatique, car le cron peut traiter d’autres opérations applicatives en attente. Aucun changement de la tâche Windows ni lancement de cron n’a eu lieu ; autorisation explicite requise avant cette activation.
### Activation autorisée et preuve Chat de bout en bout

Après autorisation explicite, sauvegarde de la tâche Windows dans `cron-before-repair.xml`, rattachement au SID de la session interactive avec privilèges limités et activation de StartWhenAvailable. La modification ne suffit pas à obtenir des cycles courts et réguliers : l’ancienne instance cron est restée active jusqu’à sa limite ; une nouvelle exécution automatique a démarré à 17:21:32, avec heartbeat réel à 17:21:34. Les lancements suivants restent refusés pendant qu’elle tourne. La causalité du nom court n’est donc pas établie ; durée des listeners et exécution périodique restent à diagnostiquer. Aucun mot de passe enregistré, aucune élévation de la tâche.

Une exécution directe autorisée du cron a rétabli temporairement l’état KNOWLEDGE_READY. Elle a été arrêtée une fois l’exécution automatique constatée afin de ne pas maintenir deux crons concurrents. Pas de preuve de fin réussie du cycle complet ; ne pas qualifier le planificateur de réparé.

Deux générations réelles réussies dans le navigateur, membre Microsoft distinct, dossier synthétique sélectionné, modèle Claude Haiku Latest :
- Question sur le code : réponse LAGON-4827-K7M4, une source cliquable Avatawork-RAG-test.txt, lien SharePoint exact.
- Question sur une date de livraison absente : indique que le document ne permet pas de répondre, distingue correctement la date de validation fictive du 5 septembre 2026 d’une date de livraison, citation correcte.

Conversation locale de preuve : `/app/chat/01a07295-9735-70c3-a5b5-f2cdb997edc8`. Coût affiché cumulé : 35,57 crédits locaux. Les contenus utilisés sont exclusivement synthétiques. Ces preuves lèvent le manque de validation de la réponse finale Chat et du cas d’information absente pour ce scénario ; elles ne valent pas validation de corpus métier, charge ou révocation. Le test de refus réel reste bloqué par l’absence de gestionnaire des permissions SharePoint.
### Cron stabilisé sur les cycles locaux observés

Diagnostic et corrections détaillés dans `cron-stability-2026-09-05.md`. Causes confirmées : retries Temporal illimités avec serveur absent, découverte SharePoint sans budget de durée, puis plantage natif de php_grpc.dll à la fermeture. Corrections : délais et budgets, reprise par curseur, isolation du RPC sous Windows, verrou commun CLI/planificateur et preuve de fin séparée.

Deux cycles automatiques consécutifs après isolation se terminent avec code Windows 0 : fin 18:07:02 UTC en 29,921 s et fin 18:08:05 UTC en 32,213 s. Tâche réactivée, cadence une minute. Suite complète : 2 370 tests / 41 968 assertions / aucun échec / deux skips ; test de verrou supplémentaire réussi (1 test / 6 assertions). Les 44 tests SharePoint ont été réexécutés après isolation. Temporal reste absent : les imports concernés attendent une disponibilité réelle, ils ne sont pas déclarés terminés. La correction ne vaut pas qualification de charge ni réparation de la DLL native.

### Temporal local désormais opérationnel
Voir temporal-sharepoint-local-2026-09-05.md : serveur persistant, worker avec pollers vérifiés, correction du proxy d’activité, workflow synthétique succeeded. Deux anciens imports terminent en IMPORT_POLICY_FAILED ; ils ne sont pas déclarés réussis. Relance locale fournie, aucune qualification production ni démarrage automatique après reboot.
