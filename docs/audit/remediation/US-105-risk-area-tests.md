# US-105 à US-110 — Tests des zones à risque et fichier `samples.php`

Date : 2026-09-30. Suite de [US-100-coverage.md](US-100-coverage.md).
Documentation : [docs/developer/COVERAGE.md](../../developer/COVERAGE.md).

## État des stories

| Story | Sujet | État |
| --- | --- | --- |
| US-105 | Tests d'autorisation | fait |
| US-106 | Tests du stockage de fichiers | fait |
| US-107 | Tests des appels aux fournisseurs d'IA | fait sur trois fournisseurs ; les autres restent à couvrir |
| US-108 | Tests de la suppression de données | fait |
| US-109 | Tests de l'export de données personnelles | fait |
| US-110 | `samples.php` | déplacé hors de `src/` ; **le fichier n'était pas du code mort** |

## Résultat

| | Avant | Après |
| --- | --- | --- |
| Tests de la suite unitaire | 1 638 | 1 770 |
| Couverture des lignes | 40,09 % | 41 % |
| Ai | 39,87 % | 41,72 % |
| Privacy | 79,01 % | 83,9 % |
| User | 65,12 % | 65,31 % |

Tous les tests tournent dans la CI, dans le job PHPUnit et dans le job de
couverture. La référence de non-régression est relevée à 41 %.

## US-110 — `samples.php`

La fiche constate que le fichier n'est référencé que par la baseline
d'analyse statique. La vérification d'usage montre autre chose :

| Vérification | Résultat |
| --- | --- |
| Recherche dans le code | `SpeechService::getVoiceList()` le charge par `include __DIR__ . '/samples.php'` |
| Autoload | non concerné : le fichier ne déclare aucune classe |
| Routes | aucune |
| Contenu | table de 78 Ko : pour chaque voix Azure, l'adresse de son extrait sonore |

Le supprimer aurait vidé la liste des voix Azure : une voix sans extrait
n'est pas proposée. Ce sont des données, pas du code mort.

| Action | Détail |
| --- | --- |
| Déplacement hors de `src/` | `data/azure-voice-samples.php`, à côté des autres tables de données du projet |
| Chargement | `SpeechService` lit le nouvel emplacement |
| Baseline d'analyse statique | réécrite : les 34 empreintes du fichier disparaissent, ainsi que les dettes déjà résorbées par les stories précédentes ; aucune empreinte ajoutée |
| Test | `AzureSpeechVoiceListTest`, 5 tests : la table existe hors de `src/`, ne pointe que vers le fournisseur, et la liste des voix l'utilise |

Le dossier `data/` est copié dans l'image Docker comme le reste du dépôt.

## US-105 — Autorisation

| Critère | Tests |
| --- | --- |
| Rôles administrateur et utilisateur | `AuthorizationMiddlewareTest`, 23 tests : visiteur anonyme et compte inactif refusés partout, utilisateur ordinaire refusé sur toute l'administration, administrateur admis ; chaque gestionnaire de l'administration est derrière la garde, vérifié par réflexion sur tout le dossier |
| Accès inter-workspace refusé | `CrossWorkspaceAccessControlTest`, 11 tests sur les modèles et les voix : membre d'un autre espace refusé en lecture, modification et suppression ; voix d'un espace inutilisable depuis un autre |
| Déjà en place | `WorkspaceAccess41Test`, `WorkspaceUsageAuthorizationTest`, `LibrarySourceAuthorizationTest`, et la suite S3 `StoredFileAccessTest` pour les fichiers |

| Fichier de `src/` | Avant | Après |
| --- | --- | --- |
| `AuthorizationMiddleware.php` | 0 % | 100 % |
| `PresetAccessControl.php` | 0 % | 86 % |
| `VoiceAccessControl.php` | 0 % | 87 % |

Constat corrigé, correction C2-35 du lot 2 : la garde
reconnaissait les routes d'authentification et d'administration par la
présence de `/auth/` ou de `/admin` n'importe où dans le chemin. Elle
compare désormais le début du chemin à une liste exacte de préfixes,
`/api/auth` et `/admin`, segment entier compris. `AuthorizationMiddlewareTest`
vérifie qu'un chemin contenant `/auth/` au milieu reste fermé aux visiteurs
anonymes et qu'un chemin contenant `/admin` au milieu, ou `/administration`,
n'est pas réservé aux administrateurs.

## US-106 — Stockage de fichiers

`FileStorageRiskTest`, 28 tests, sur un vrai répertoire temporaire.

| Critère | Ce qui est vérifié |
| --- | --- |
| Upload | fichier écrit dans le stockage, relu à l'identique |
| Téléchargement | refusé à qui ne peut pas lire le fichier ; adresse de courte durée pour qui le peut ; une adresse signée n'ouvre que son fichier ; contenu actif toujours téléchargé, jamais affiché |
| Suppression | dans le stockage enregistré avec le fichier, pas dans le stockage courant ; fichier privé supprimé du stockage privé seulement ; suppression d'un fichier déjà absent sans erreur |
| Chemins | clé sortant du stockage refusée en écriture, lecture, suppression et test d'existence ; chemin absolu ramené dans le stockage ; lien symbolique non suivi ; sept chemins de téléchargement dangereux refusés avant toute recherche |
| Déjà en place | `UploadPolicyTest`, `SafeFileRemoverTest` (US-023, US-026), `StoredFileRequestHandlerTest`, suite S3 (US-075) |

| Fichier de `src/` | Avant | Après |
| --- | --- | --- |
| `FileService.php` | 0 % | 100 % |
| `StoredFileDelivery.php` | 0 % | 90 % |

## US-107 — Appels aux fournisseurs d'IA

`AiProviderFailureTest`, 29 tests, fournisseurs simulés : Anthropic,
Cohere, Speechify.

| Critère | Ce qui est vérifié |
| --- | --- |
| Erreurs | clé refusée signalée sans jamais apparaître dans le message ; erreur interne, surcharge, page de passerelle, modèle inconnu : tous ramenés à une erreur applicative |
| Quotas | quota épuisé : une seule requête, aucune boucle de relance |
| Timeouts | fournisseur qui ne répond pas : l'appel échoue, il ne reste pas bloqué |
| Repli | la clé apportée par l'espace de travail passe avant celle de la plateforme ; la clé de la plateforme sert si l'espace n'en a pas ; une clé d'espace refusée ne bascule pas en silence sur la clé de la plateforme ; la clé d'un autre fournisseur n'est jamais envoyée |
| Déjà en place | `OpenAiClientRetryTest` : trois relances au plus sur limite de débit ; `FalProviderFailureHandlingTest` : erreurs définitives et temporaires, crédits libérés |

| Fichier de `src/` | Avant | Après |
| --- | --- | --- |
| `Anthropic/Client.php` | 46 % | 74 % |
| `Cohere/Client.php` | 0 % | 67 % |
| `Speechify/Client.php` | 0 % | 69 % |

Limites : il n'existe pas de repli automatique d'un fournisseur vers un
autre dans l'application ; le seul repli est celui des clés. Les clients
Ollama, ElevenLabs, Custom, StabilityAi et Aimlapi ne sont pas couverts par
ces tests. Depuis la correction C2-23 du lot 2 : les six clients
restants, ElevenLabs, Ollama, Stability AI, AI/ML API, Luma et xAI, sont
couverts par `AiProviderCoverageTest` (clé refusée, quota, 5xx, délai) ;
ElevenLabs et AI/ML API contrôlent le code de réponse du fournisseur ; le
délai d'inactivité du client HTTP est de 120 secondes, la durée totale de
600 secondes au plus.

## US-108 — Suppression de données

`PrivacyErasureSafeguardsTest`, 31 tests.

| Critère | Ce qui est vérifié |
| --- | --- |
| Garde-fous `PRIVACY_ERASURE_ENABLED` | l'effacement ne s'exécute qu'avec les trois gardes réunies : activation, version de politique, attestation externe ; huit cas où une seule manque ; désactivé par défaut ; attestation modifiée après approbation refusée |
| Suspension légale | bloque l'effacement de la personne concernée seulement ; une suspension levée ou expirée ne bloque plus |
| Dry-run | la commande n'appelle que l'inventaire, n'écrit rien, n'affiche jamais l'identifiant ; `--dry-run` l'emporte sur toute autre option |
| Bornes de la commande | identifiant invalide refusé avant tout appel ; nombre d'étapes borné de 1 à 20, file de 1 à 100 ; arrêt dès qu'une étape est bloquée |
| Effacement RGPD | `PrivacyErasureWorkflowTest`, existant : ordre stockage puis base, reprise après échec, contenu partagé conservé |

| Fichier de `src/` | Avant | Après |
| --- | --- | --- |
| `PrivacyErasureCommand.php` | 0 % | 100 % |
| `PrivacyGovernance.php` | 85 % | 96 % |

## US-109 — Export de données personnelles

Cinq tests ajoutés à `PrivacyErasureWorkflowTest`, sur la base de test
existante.

| Critère | Ce qui est vérifié |
| --- | --- |
| Export complet | chaque catégorie déclarée est présente, dans l'ordre, avec un manifeste dont le nombre d'enregistrements correspond ; deux exports successifs sont identiques |
| Périmètre de l'utilisateur uniquement | l'export d'un autre compte ne contient rien de la personne ; le profil n'expose aucune colonne de mot de passe, de jeton ou de secret ; test existant sur les données d'un autre espace et les secrets |
| Point d'entrée | réponse en téléchargement privé, non mise en cache ; seul l'appelant est exporté ; le journal d'audit ne garde que des compteurs et des pseudonymes |

| Fichier de `src/` | Avant | Après |
| --- | --- | --- |
| `ExportAccountDataRequestHandler.php` | 0 % | 100 % |

## Contrôles

| Contrôle | Résultat |
| --- | --- |
| Suite PHPUnit complète | 1 770 tests réussis |
| Suite Vitest | 92 tests réussis |
| Barrière de dette statique | réussie, baseline réduite |
| Semgrep sur le code modifié, Gitleaks, chaîne d'approvisionnement | aucun constat |

Un seul fichier de `src/` change de comportement : `SpeechService.php`,
pour le nouvel emplacement de la table des voix.
