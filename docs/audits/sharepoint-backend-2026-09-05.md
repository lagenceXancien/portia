# Audit SharePoint backend — 5 septembre 2026

## Périmètre et résultat

Travail réalisé sur la branche courante, sans commit ni changement de branche. Périmètre: connexion aux bibliothèques/dossiers SharePoint côté backend, découverte, import, extraction, orchestration cron/Temporal, écriture et états exposés par l'API Sources. Microsoft SSO, le frontend, AX BRAIN et le code Rag sont audités par les autres intervenants.

Le parcours comportait des défauts reproductibles qui pouvaient perdre une page de découverte, supprimer logiquement un fichier encore présent, bloquer les imports après un retour de Temporal au cron standard, ignorer les quotas, ou republier une ancienne version extraite lentement. Les corrections ci-dessous sont accompagnées de tests de comportement et d'un test Doctrine sur une vraie base SQLite en mémoire.

Ce rapport ne constitue pas une certification de production. La lecture Graph réelle a depuis été exercée sur le seul fichier synthétique fourni (537 octets, égalité SHA-256 et octet pour octet); les compléments ci-dessous décrivent ces preuves. Le cluster de workers, la charge à grande échelle et l'autorisation Service distante restent des validations distinctes.

## Défauts corrigés et preuves

| Gravité | Défaut observé | Comportement corrigé | Preuve |
| --- | --- | --- | --- |
| P1 | Une page atteignant exactement le budget faisait perdre sa continuation. La découverte pouvait être déclarée terminée trop tôt. | Continuation conservée même au budget exact; taille Graph constante de 100 et reprise à l'intérieur d'une page. | Tests budget exact, page de 25 éléments avec budget 20, seconde page conservée. |
| P1 | Saturation de la queue rejouait les dossiers déjà traités et gonflait les compteurs. | Reprise à l'élément différé; folders et compteurs antérieurs ne sont pas dupliqués. | Deux reprises consécutives en quota plein. |
| P1 | Une erreur Graph en cours de découverte perdait les progrès de la passe. | Curseur et position en cours persistés avant état interrupted. | Premier lot acquis puis 429 sur la page suivante; reprise uniquement de cette page. |
| P1 | Absence dans une pagination de type snapshot assimilée à une suppression. | Confirmation Graph avec identité service avant toute suppression: 404/410 ou sortie du dossier racine. | Fichier absent de children mais présent via item conservé; 404 confirmé invalidé. |
| P1 | freshness() assimilait timeout, 429, 503, 403 utilisateur et erreurs de payload à une suppression commune. | Ces erreurs remontent sans supprimer la provenance commune; seuls les constats d'absence autoritaires du mode service peuvent invalider. | Cas 429/503/timeout/403/payload et cas 404. |
| P1 | Jobs distincts d'un même fichier pouvaient traiter des versions en parallèle. | Verrou DB court du drive puis du job et recherche d'un autre job en traitement pour workspace+drive+item. L'autre version reste queued sans consommer d'essai. Aucun verrou pendant les appels réseau. | Tests service et vraie SQLite: garde persistée, compteur de tentative, transaction fermée au moment du download. |
| P1 | Le contrôle eTag précédait l'extraction: une ancienne extraction lente pouvait soumettre une version dépassée. | Relecture eTag après scan/extraction, avant création de provenance et soumission à RAG. | Modification simulée pendant extraction: code SHAREPOINT_SOURCE_CHANGED et zéro provenance créée/ingestion. |
| P1 | Paramètres UUID DQL non typés donnaient silencieusement zéro résultat pour quotas et listes d'annulation. | Typage uuid_binary explicite dans les requêtes import/write concernées. | SQLite: deux imports et une écriture actifs correctement comptés et listés, par workspace et tenant. |
| P1 | Unbind/révocation en cours de transfert n'était pas systématiquement recontrôlé. | Vérification des états connection/site/drive/binding avant download, après download, après scan et après extraction; refresh Doctrine des ressources. | Révocation avant transfert et pendant extraction; annulation pendant transfert et scan; aucune indexation. |
| P1 | Le téléchargement pouvait récupérer les octets avant de vérifier la racine du binding. | itemWithinRoot avant tout téléchargement. | Test HTTP vérifiant la méthode et la racine attendues. |
| P1 | En mode standard, une liste de workspaces pilotes Temporal encore définie suffisait à les exclure du traitement. | Exclusion des pilotes uniquement quand le mode effectif est temporal. | Test d'exécution du listener avec mode standard et pilote configuré. |
| P1 | Heartbeat Temporal à 30 secondes mais un seul heartbeat envoyé, avant tout le travail synchrone. | Suppression du timeout heartbeat incohérent; timeout start-to-close de 20 minutes conservé. Récupération cron à 25 minutes, au-delà de cette durée. | Contrat SDK inspecté; tests de contrat existants passent. Pas de worker Temporal réel exécuté ici. |
| P1 | Activité Temporal pouvait lire des entités obsolètes depuis son EntityManager durable et annoncer succès sans document distant. | Refresh du job et du document distant; READY seul donne succeeded; absent/failed donne failed; stale/deleting/deleted termine cancelled. | Six états distants simulés, dont changement de statut observé seulement au refresh. |
| P2 | POST /sources/sharepoint/{id}/sync énumérait et réservait les fichiers pendant la requête HTTP. | Transition de queue et flush rapides; cron assure la découverte. | Inspection du handler, lint et suites; pas de requête Graph synchrone dans le handler. |
| P2 | Anciennes lignes READY masquaient les états action_required/interrupted et les ressources suspendues. | Priorité aux états de contrôle et aux états réels des ressources. | Test source suspendue et binding révoqué. |
| P2 | Une ligne processing/indexing ancienne masquait éternellement un scheduler absent. | Seule une progression récente, de moins de 25 minutes, peut masquer temporairement le manque de heartbeat. | Indexation datant d'une heure = interrupted; import de cinq minutes = preparing. |
| P2 | Sources action_required jamais réévaluées automatiquement. | Cron réévalue aussi ces sources: réparation de configuration et nouveaux fichiers dans un dossier initialement vide peuvent être détectés. | Requête repository inspectée, suites et lint. |
| P2 | Erreur métier IMPORT_POLICY_FAILED écrasée par IMPORT_FAILED puis réessayée comme panne de service. | Code de politique préservé; défaillances temporaires laissées au coordinateur d'import. | Test de préservation du code; codes et Retry-After vérifiés. |
| P2 | Transports initiaux et timeout de stream n'étaient pas toujours réessayables. | Transport initial, 429, 5xx et timeout de stream classés avec un code sûr et un délai borné. | MockHttpClient: transport, 429, 503, stream interrompu. |
| P2 | Sur Windows, tentative de suppression de la quarantaine avant fermeture du handle. | Fermeture du handle avant unlink; aucune quarantaine partielle conservée sur échec. | Timeout de stream et comparaison des fichiers temporaires. |
| P2 | Rejouer une réservation sans eTag explicite pouvait être rejeté malgré une clé idempotente identique. | La version observée lors de réservation ne fait pas échouer la répétition du même appel sans eTag explicite. | Test réservation existante avec eTag implicite. |
| P2 | Version identique déjà importée dans un autre binding empêchait l'import d'une deuxième source. | Vérification d'équivalence limitée au binding; une ancienne provenance d'un autre binding n'est pas marquée changed. | Test même item/version vers un deuxième binding. |
| P2 | Une reprise d'upload pouvait rester RUNNING après conflit ou résultat réseau incertain. | Même persistance des états conflict/failed/unknown_outcome que lors de l'exécution initiale. | Trois reprises simulées: 409, 403 et résultat incertain. |
| P1 | Suppression de source appelait Pinecone avant de persister la révocation locale. | Révocation binding et provenances manquantes persistées avant la purge distante. | Inspection du handler et contrat de remove() croisé avec agent Rag. |

## Contrat SharePoint → Rag / active_operation

1. Le job SharePoint acquiert son droit de traitement par une transaction courte. Les versions du même item d'un drive ne sont pas téléchargées/extraites simultanément par le chemin normal.
2. Les checkpoints de contrôle rechargent les états locaux. Le contenu est scanné puis extrait. L'eTag est relu après extraction avant publication.
3. Une provenance décrit la version observée. Le managed RAG sélectionne son document par workspace+binding+item.
4. RagRemoteOperationEntity active l'identifiant local de l'opération sur ce document; une nouvelle opération remplace cette autorité.
5. ManagedRagIngestionService et ManagedRagReconciliationService rechargent cette autorité avant d'appliquer une réponse distante. Une ancienne opération ne doit pas repasser le document à READY après remplacement, stale ou suppression.
6. Un job SharePoint SUCCEEDED signifie que le transfert au managed RAG a été effectué. Le document distant peut encore être INDEXING. L'activité Temporal et le statut Sources doivent donc continuer à distinguer import local et disponibilité réelle pour les réponses.
7. Le remote READY demeure soumis aux contrôles d'accès lors de retrieval. L'agent Rag renforce séparément ces contrôles site/drive/connection.

Le numéro source_version actuel est global à workspace+drive+item, tandis que le document RAG est distinct par binding. La garde par drive/item protège la génération concurrente de ces numéros dans le chemin standard.

## Matrice de parcours restant à exercer en environnement intégré

| Étape | Automatisé dans ce sous-audit | Validation réelle complémentaire |
| --- | --- | --- |
| Tenant entreprise + connexions Microsoft | Hors périmètre délégué | SSO utilisateur neuf/existant, consentements, moindre privilège, réauthentification. |
| Sites.Selected + bibliothèque + dossier racine | Guards browser et tests de binding existants | Tenant pilote avec sites autorisés/non autorisés et dossiers déplacés. |
| Source initialement vide et ajout ultérieur | Replanification corrigée | Ajouter un fichier dans une source vide et constater son indexation automatique. |
| Bibliothèque >200 fichiers et sous-dossiers | Pagination/budget/queue contrôlés | Bibliothèque pilote réelle, plusieurs pages et modifications pendant parcours. |
| Réservation + téléchargement | HTTP simulé + SQL réelle | Graph réel 302, download préauthentifié et eTag observé. |
| Antivirus + formats | Scanner simulé, politiques existantes | Exécutable configuré, fichier sain, EICAR contrôlé, documents corrompus/vides. |
| Indexation Pinecone + réponses AX BRAIN | Contrat et états croisés, tests agent Rag séparés | Upload synthétique, contexte retrouvé, citation et contrôle d'accès effectif. |
| Reprise cron et Temporal | Listener, état durable et activité simulés | Redémarrage processus, kill pendant transfert, indisponibilité réseau, saturation. |
| Versions concurrentes | Garde et SQL SQLite + eTag pendant extraction | Deux processus sur la base cible, mise à jour pendant scan/upload distant. |
| Révocation/suppression | Guards et confirmations d'absence | Révocation Microsoft réelle, exclusion immédiate retrieval, purge distante confirmée. |
| Écriture SharePoint | Politiques/états/reprises simulés | Petit upload, upload avec session, conflit de nom, coupure entre chunks. |

## Limites encore ouvertes

- Pas de lease distribuée par source de découverte. Deux crons peuvent parcourir la même source, produire des tentatives de réservation concurrentes et faire progresser un curseur de manière redondante. Les clés uniques limitent les doublons de jobs; la confirmation Graph avant suppression protège les fichiers encore présents. Le coût et le progrès sous multi-cron restent à mesurer.
- La découverte utilise children et des passes de rafraîchissement, pas un flux delta Graph. L'ordre d'une page peut changer entre deux reprises; des nouveaux fichiers peuvent attendre la passe suivante. Le contrôle d'absence évite d'assimiler cette situation à une suppression.
- Le compteur de tentative est désormais une génération d'autorité vérifiée avec l'état du job sous verrou court à chaque transition. Des tests simulent l'ancien worker encore vivant après reprise, y compris son retour de Pinecone. Un test réellement multi-processus sur la base cible et un kill de worker restent à exécuter.
- L'annulation d'un import isolé pendant l'appel d'upload Pinecone lui-même n'a pas de garantie bout en bout testée ici. La révocation d'un binding est bloquée au retrieval; pour une annulation de job seule, la publication distante doit être croisée avec l'agent Rag.
- La migration active_operation_id est une dépendance du déploiement Rag; elle relève de l'agent Rag et ne doit pas être omise.
- CommandMalwareScanner exige MICROSOFT_IMPORT_SCANNER_COMMAND. Aucune preuve de disponibilité du binaire réel n'a été produite ici. Une absence de scanner bloque le traitement.
- Intake RAG autorisé actuellement: PDF, DOCX, TXT, MD, CSV, JSON, HTML/HTM, jusqu'à 25 MiB. PPTX/XLSX ne sont pas pris en charge par cette politique d'import, même si l'upload vers SharePoint autorise ces formats.
- Les limites de débit et la capacité réelle du tenant Graph, du scanner, de l'extraction et de Pinecone demandent une charge représentative. Aucun objectif chiffré de latence/disponibilité n'a été fourni.
- L'état UNKNOWN_OUTCOME d'une écriture demeure volontairement distinct du succès. Une reprise automatique après résultat ambigu exige une preuve distante avant toute nouvelle écriture; ce parcours n'est pas validé en réel.
- Le lot RAG principal a ajouté une intention durable de purge pendant la coupure globale, avec exclusion locale immédiate et reprise idempotente après réactivation globale et de l’espace. Le contrat de maintenance documente les limites de désactivation durable.

## Validation obtenue

- Nouveaux tests ciblés: **42 tests, 131 assertions, PASS**.
- Dernier checkpoint de suite Microsoft complète: **185 tests, 712 assertions, PASS**.
- Syntaxe PHP vérifiée sur les fichiers touchés; git diff --check sans défaut de whitespace dans ce périmètre.
- Base du test SQL: SQLite en mémoire, schema Doctrine réel; aucun document ou tenant réel modifié.
- Fichiers de tests: tests/Unit/Microsoft/SharePointWorkflowReliabilityTest.php, SharePointContentReaderReliabilityTest.php, SharePointImportClaimDoctrineTest.php.

Les validations globales frontend/PHP, la migration locale et les sondes Pinecone réelles effectuées par les autres agents doivent être réunies au rapport de livraison principal.


## Complément de diagnostic live et picker (même session)

Des lectures Microsoft Graph limitées aux métadonnées techniques ont ensuite été autorisées et exécutées avec l'identité Microsoft du propriétaire, sans affichage de noms/contenus/secrets et sans nouvelle ingestion.

- La sélection de bibliothèque locale a root_item_id = null; le binding possède déjà l'identifiant exact renvoyé par Graph /root. Aucun identifiant de racine/binding n'a été modifié en base.
- L'ancien browser construisait /items/root/children pour cette sélection héritée. La résolution de /root précède désormais children/breadcrumbs quand la racine n'est pas stockée ou est un alias.
- Vérification live du picker après correctif: succès, deux dossiers visibles, pas de continuation.
- Les trois documents RAG examinés ont des identifiants drive/site/provenance cohérents entre enregistrements, mais Graph renvoie 404 lors d'un GET direct item sans aucune traversée de racine. Leur problème n'est donc pas causé par le guard d'ancêtres. Ils n'ont pas été supprimés, réingérés ou modifiés.
- Un autre défaut de confinement a été corrigé: l'égalité bindingRoot = driveRoot n'autorise plus le raccourci de bibliothèque entière sans confirmation Graph /root. Une sélection de drive restreinte à un sous-dossier conserve donc sa frontière.
- Tests supplémentaires dans SharePointBindingTest: racine absente, alias dans breadcrumbs, alias restant dans un sous-dossier configuré et rejet d'un sibling hors sous-dossier même quand bindingRoot = driveRoot. Suite binding complète: 16 tests, 27 assertions, PASS.

Le lot principal a ensuite corrigé CommandMalwareScanner (timeout, sortie bornée, panne réessayable) et exécuté le binaire configuré sur un fichier synthétique sain avec succès. Voir le rapport consolidé et scanner-live.log pour cette preuve complémentaire.

## Complément : publication, annulation et génération de tentative

La revue croisée avec le sous-lot RAG a démontré qu'une annulation pendant le transfert distant pouvait être écrasée par le retour tardif d'un worker. Correction effectuée :

- Claim capture `attempt_count` sous verrou et chaque transition compare ce numéro **et** un état encore en traitement. Un même état DOWNLOADING/INDEXING appartenant à la tentative suivante ne suffit plus à autoriser l'ancien worker.
- Scan, extraction, contrôle Graph final puis publication s'encadrent de transactions courtes. Aucun téléchargement, scan, extraction ni appel fournisseur ne se déroule dans ces transactions.
- La provenance de la tentative est persistée sur le job avant Pinecone. Annulation et récupération retirent immédiatement l'autorité de cette provenance exacte par `invalidateProvenance`, sans suppression distante et sans toucher la nouvelle provenance d'une autre tentative.
- Les exceptions rechargent le job avant de décider fail/retry. RETRY_WAIT, CANCELLED, SUCCEEDED et une autre génération restent intacts. Une réussite déjà commitée avec la même provenance ne peut pas être invalidée par une exception observée après coup.
- La récupération cron revérifie le timestamp et l'état après prise de verrou; une sélection ancienne ne peut interrompre une progression récente. Temporal recherche désormais le document distant de la provenance exacte du job.

Validation ciblée : 44 tests, 164 assertions, dont annulation pendant upload Pinecone, nouvelle tentative pendant upload, ancien retour ou échec de téléchargement, reprise avant le prochain claim, extraction de l'ancienne génération et sélection de récupération devenue périmée. Le test SQLite vérifie la persistance des gardes et que Doctrine reste utilisable après un refus attendu. PHPStan passe sur les sept fichiers produit de ce complément.

## Complément : fichier pilote synthétique réel

Le fichier fourni par l'équipe a été retrouvé exactement dans la bibliothèque sélectionnée, sous `4. Outils opérationnels/Avatawork-RAG-test.txt`. Une seule lecture de contenu a eu lieu et les 537 octets concordent exactement avec le TXT local synthétique. Aucune mutation Graph, aucune création de source ni ingestion n'a été effectuée lors de ce probe; le renouvellement normal du credential a été persisté par le coffre existant.

Un runner privé, ignoré par git, a été préparé avec dry-run par défaut et manifeste durable. Il ne peut importer que l'ID/eTag/hash confirmés, crée une liaison et un dossier locaux sans SourceScope et conserve le résultat pour un contrôle par deuxième compte. Son nettoyage séparé révoque et purge uniquement les documents RAG confirmés synthétiques; il ne supprime rien dans SharePoint ni l'assistant partagé. L'exécution réelle et les résultats AX BRAIN sont consignés par la tâche principale après stabilisation des gardes ci-dessus.