# Gate 4 — Import SharePoint explicite pour le RAG

Statut d’entrée : Gate 3 validée  
Statut de sortie attendu : GO vers Gate 5  
Priorité : P0  
Portée : copie contrôlée de documents choisis ; aucun import automatique de bibliothèque

## Objectif

Permettre à un utilisateur autorisé d’importer explicitement certains documents SharePoint dans Avatawork pour le RAG, sans transformer la navigation en synchronisation implicite et sans perdre la provenance ou les contrôles d’accès.

SharePoint reste le système source. L’import crée une copie Avatawork gouvernée par le workspace, avec provenance, version et cycle de vie propres.

## Principes

- Aucun téléchargement au simple affichage d’un dossier.
- L’utilisateur doit déclencher et confirmer l’import.
- Le téléchargement est backend-only ; aucun token ou download URL Graph dans le navigateur.
- L’autorisation déléguée est utilisée pour un import interactif.
- Un traitement de reprise app-only n’est autorisé que si la politique approuvée l’exige et si le document reste dans un site `Sites.Selected/read`.
- Un document importé ne conserve pas automatiquement les ACL SharePoint comme ACL locales ; les ACL Avatawork du WorkFolder s’appliquent à la copie.
- Le changement ou retrait ultérieur des droits SharePoint ne supprime pas silencieusement la copie : il déclenche la politique de gouvernance et un état explicite.

## Epic G4-A — Modèle de provenance et de version

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G4-A01 | P0 | L | Créer `SharePointDocumentProvenanceEntity` liée à workspace, WorkFolder, binding, site, drive, item et document Avatawork | Gate 3 | Toutes les relations de sécurité sont non nulles et cohérentes |
| G4-A02 | P0 | M | Conserver `webUrl`, eTag, cTag si utile, hash contenu, taille, MIME et modified date | G4-A01 | Provenance consultable sans accéder au token ou au contenu source |
| G4-A03 | P0 | M | Conserver acteur, mode d’accès, date d’import, application utilisée et version du pipeline | G4-A01 | Audit d’un import reproductible et attribuable |
| G4-A04 | P0 | M | Créer un état `CURRENT`, `SOURCE_CHANGED`, `SOURCE_MISSING`, `ACCESS_REVOKED`, `DELETED_LOCAL` | G4-A01 | Aucun état source n’entraîne un écrasement ou effacement silencieux |
| G4-A05 | P0 | M | Définir unicité et idempotence sur workspace/source item/version | G4-A01/A02 | Même item + même eTag/hash ne crée pas de doublon |
| G4-A06 | P0 | M | Permettre plusieurs versions explicites d’un même item | G4-A04/A05 | Une nouvelle version conserve le lien vers la précédente |
| G4-A07 | P0 | M | Ajouter provenance aux exports, inventaires et effacements de vie privée | G4-A01 | Export et suppression respectent workspace et politique de rétention |

## Epic G4-B — Commande et autorisation d’import

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G4-B01 | P0 | M | Créer `RequestSharePointDocumentImportCommand` avec workspace, WorkFolder, binding, item ID et eTag observé | G4-A/Gate 3 | Aucune URL fournie par l’utilisateur n’est téléchargée directement |
| G4-B02 | P0 | M | Vérifier `WORK_FOLDER_EDIT`, membership, identité Microsoft et connexion déléguée active | G4-B01 | Utilisateur sans droit Avatawork est bloqué avant Graph |
| G4-B03 | P0 | M | Revalider l’accès SharePoint et les métadonnées avant création du job | G4-B01 | Utilisateur sans droit SharePoint est refusé |
| G4-B04 | P0 | M | Exiger confirmation UI présentant nom, taille, version et destination | G4-B01/B03 | Aucun import déclenché par navigation, preview ou ouverture |
| G4-B05 | P0 | M | Créer une idempotency key et une réservation transactionnelle du job | G4-B01 | Double clic ou retry HTTP ne crée pas deux jobs |
| G4-B06 | P0 | M | Limiter extensions, types MIME et tailles selon configuration approuvée | G4-B03 | Fichier hors politique refusé avant téléchargement lorsque possible |
| G4-B07 | P0 | S | Ne jamais accepter une URL SharePoint générique via l’import URL existant | G4-B01 | URL protégée reçoit une erreur orientant vers le connecteur SharePoint |

## Epic G4-C — Téléchargement backend sécurisé

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G4-C01 | P0 | M | Créer `SharePointContentReaderInterface` par IDs validés, jamais par URL arbitraire | G4-B | Appel limité au site/drive/item du binding |
| G4-C02 | P0 | L | Télécharger en streaming vers une zone temporaire privée avec limite dure de taille | G4-C01 | Pas de chargement complet en mémoire ; fichier partiel supprimé après erreur |
| G4-C03 | P0 | M | Contrôler type annoncé, extension, magic bytes et cohérence MIME | G4-C02 | Fichier déguisé rejeté ou mis en quarantaine |
| G4-C04 | P0 | M | Calculer le hash pendant le streaming et conserver eTag/modified observés | G4-C02 | Hash reproductible et aucune seconde lecture nécessaire |
| G4-C05 | P0 | L | Intégrer antivirus ou service de scan avec quarantaine fail-closed | G4-C02 | Aucun fichier non scanné n’entre dans le corpus |
| G4-C06 | P0 | M | Revalider eTag avant ou après téléchargement selon capacités Graph | G4-C04 | Changement concurrent produit `SOURCE_CHANGED`, pas une version ambiguë |
| G4-C07 | P0 | M | Nettoyer zone temporaire à succès, échec, annulation et expiration | G4-C02 | Test d’absence de résidus sensibles |
| G4-C08 | P0 | M | Contrôler coupe-circuit avant acquisition, téléchargement et reprise | G4-C01 | Révocation d’urgence arrête le prochain point de contrôle |

## Epic G4-D — Orchestration et jobs

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G4-D01 | P0 | L | Créer ou adapter un job asynchrone workspace-scoped avec états détaillés | G4-B/C | `QUEUED`, `DOWNLOADING`, `SCANNING`, `EXTRACTING`, `INDEXING`, `SUCCEEDED`, `FAILED`, `CANCELLED` |
| G4-D02 | P0 | M | Définir idempotence et reprise par étape | G4-D01 | Crash/replay ne duplique ni fichier, ni unité RAG, ni coût |
| G4-D03 | P0 | M | Définir retries sûrs, budgets, backoff, timeouts et dead-letter | G4-D01 | Échec permanent ne boucle pas indéfiniment |
| G4-D04 | P0 | M | Recharger et vérifier le contexte workspace/tenant/binding à chaque étape | G4-D01 | Aucun contexte de requête utilisateur sérialisé n’est tenu pour autorité |
| G4-D05 | P0 | M | Annuler les jobs en attente lors de suspension, déconnexion ou révocation | G4-D01 | Job annulé ne reprend pas après redémarrage worker |
| G4-D06 | P0 | M | Exposer progression et erreurs bornées à l’UI | G4-D01 | Aucune stack trace, URL Graph ou nom interne de stockage exposé |
| G4-D07 | P0 | M | Ajouter quotas et backpressure par workspace/tenant | G4-D01 | Un tenant ne sature pas les imports des autres |

## Epic G4-E — Extraction et intégration RAG

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G4-E01 | P0 | M | Mapper les types supportés vers les extracteurs existants Avatawork | G4-C | Formats non supportés refusés avant indexation |
| G4-E02 | P0 | M | Créer la ressource interne dans le WorkFolder sans adapter SharePoint à Flysystem | G4-E01 | La copie locale utilise le stockage interne canonique |
| G4-E03 | P0 | M | Propager provenance et version vers les DataUnits/chunks ou métadonnées RAG | G4-A/E02 | Chaque chunk peut être relié au document et à la source SharePoint |
| G4-E04 | P0 | L | Traiter le contenu comme non fiable et séparer instructions système/contenu | G4-E01 | Cas d’injection indirecte n’obtient aucune autorité d’outil |
| G4-E05 | P0 | L | Appliquer le filtrage ACL Avatawork au retrieval, avant retour de chunks | G4-E03 | Utilisateur sans accès au WorkFolder ne récupère aucun fragment |
| G4-E06 | P0 | M | Dédupliquer par source/eTag/hash sans confondre deux workspaces | G4-A05/E03 | Même hash dans deux workspaces reste deux ressources isolées |
| G4-E07 | P0 | M | Gérer échec extraction/indexation avec compensation du fichier et métadonnées | G4-D/E02 | Pas de document « réussi » avec index absent |
| G4-E08 | P0 | M | Définir suppression locale et réindexation explicites | G4-A/E03 | Supprimer la copie n’appelle jamais DELETE dans SharePoint |

## Epic G4-F — Fraîcheur et cycle de vie

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G4-F01 | P0 | M | Créer vérification manuelle de fraîcheur par eTag/modified | G4-A/Gate 3 | Changement source signalé sans import automatique |
| G4-F02 | P0 | M | Permettre réimport explicite comme nouvelle version | G4-F01 | Version précédente conservée selon politique |
| G4-F03 | P0 | M | Gérer source supprimée ou inaccessible | G4-F01 | Provenance passe `SOURCE_MISSING` ou `ACCESS_REVOKED` |
| G4-F04 | P0 | M | Définir comportement après déconnexion SharePoint | G4-F03 | Tokens détruits, bindings inactifs ; copies locales conservées ou supprimées selon politique approuvée |
| G4-F05 | P0 | HOLD | Faire approuver politique de rétention des copies, versions et provenance | Responsable Data/DPO avant pilote | Décision signée et implémentée avant sortie Gate 5 |
| G4-F06 | P0 | M | Implémenter purge et conservation conformément à G4-F05 | G4-F05 | Test de purge, audit résiduel et absence de blob orphelin |

## Epic G4-G — API et UI

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G4-G01 | P0 | M | `POST .../sharepoint/items/{itemId}/imports` avec eTag et idempotency key | G4-B | `202` avec job opaque ; permissions documentées |
| G4-G02 | P0 | M | Routes de statut, annulation, provenance, fraîcheur et réimport | G4-D/F | Toutes workspace-scoped et documentées dans OpenAPI |
| G4-G03 | P0 | L | UI confirmation, progression, échec, provenance, source modifiée et réimport | G4-G01/G02 | Aucun import silencieux ou automatique |
| G4-G04 | P0 | M | Ajouter lien `Ouvrir dans SharePoint` depuis la copie locale | Gate 3/G03 | Revalidation et erreurs sûres |
| G4-G05 | P0 | M | Feature flag et rollout workspace-scoped pour l’import | G4-G01 | Navigation peut rester active même si import désactivé |

## Epic G4-H — Audit, observabilité et coûts

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G4-H01 | P0 | M | Auditer demande, acceptation, téléchargement, scan, indexation, réimport, annulation et purge | Tous G4 | Références pseudonymisées ; aucun contenu ou nom de fichier |
| G4-H02 | P0 | M | Métriques par tenant/workspace : états, octets, durée, erreurs, throttling et retries | G4-D | Labels bornés sans PII |
| G4-H03 | P0 | M | Mesurer coûts de stockage, extraction et embeddings avec variables explicites | G4-E | Aucun total fictif ; formule et unité conservées |
| G4-H04 | P0 | M | Alertes sur malware, fuite cross-workspace, erreurs répétées et dead-letter | G4-C/D | Runbooks liés et test d’alerte effectué |

## Epic G4-I — Tests et migrations

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G4-I01 | P0 | L | Migrations MySQL/SQLite provenance, versions et jobs | G4-A/D | Installation fraîche et upgrade réussissent |
| G4-I02 | P0 | L | Tests isolation workspace/tenant pour import, statut, provenance et retrieval | Tous G4 | Aucun contenu ou métadonnée cross-workspace |
| G4-I03 | P0 | M | Tester utilisateur sans droit Avatawork et sans droit SharePoint | G4-B | Refus à la bonne frontière |
| G4-I04 | P0 | L | Tester eTag modifié avant, pendant et après téléchargement | G4-C/F | Aucun écrasement silencieux |
| G4-I05 | P0 | L | Tester malware, MIME trompeur, taille excessive, timeout et fichier partiel | G4-C | Quarantaine/cleanup démontrés |
| G4-I06 | P0 | L | Tester crash, retry, replay et double soumission | G4-D/E | Idempotence de bout en bout |
| G4-I07 | P0 | M | Tester refresh token révoqué et permission Selected retirée pendant le job | G4-C/D | Job passe état sûr et ne continue pas |
| G4-I08 | P0 | L | Tester injection indirecte et filtrage ACL du retrieval | G4-E | Contenu malveillant sans autorité ; zéro fuite entre workspaces dans le jeu de test |
| G4-I09 | P0 | M | Tester déconnexion, suppression locale, rétention et purge | G4-F | Comportement conforme à la politique approuvée |
| G4-I10 | P0 | M | Tester redaction des logs, traces et audits | G4-H | Aucun contenu, token, nom de fichier ou URL complète |

## Critères de sortie Gate 4

- [ ] Aucun fichier n’est téléchargé pendant la simple navigation.
- [ ] Un utilisateur autorisé peut confirmer puis importer un document supporté.
- [ ] Le téléchargement reste backend-only et borné en taille.
- [ ] MIME, magic bytes et malware sont contrôlés.
- [ ] Provenance, eTag, hash et modified date sont conservés.
- [ ] Même version ne crée pas de doublon ; nouvelle version reste explicite.
- [ ] Le RAG filtre les chunks selon les ACL Avatawork.
- [ ] Les injections indirectes ne deviennent pas des instructions système.
- [ ] Révocation, déconnexion et coupe-circuit arrêtent les jobs au point de contrôle suivant.
- [ ] La politique de rétention est approuvée et testée avant Gate 5.
- [ ] MySQL et SQLite sont validés.
- [ ] Aucun contenu ou nom de fichier n’est journalisé.

## Rollback

- Désactiver le feature flag d’import tout en conservant navigation et ouverture.
- Annuler les jobs non terminés et purger les temporaires.
- Conserver les copies réussies selon la politique de rétention approuvée.
- Ne jamais supprimer ou modifier le document SharePoint source pendant le rollback.

