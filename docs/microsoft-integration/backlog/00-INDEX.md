# Backlog maître — Microsoft Entra ID, Graph et SharePoint

Niveau de décision : Investment-grade  
Statut : GO vers Gate 1 — SSO Microsoft multitenant  
Confiance : Élevée — architecture locale auditée et choix structurants validés provisoirement  
Couverture des preuves : Non mesurée  
Inconnues bloquantes pour Gate 1 : Aucune  
Décisions humaines requises avant pilote externe : nommer les responsables Sécurité, Produit, Architecture et DPO ; accepter les risques résiduels  
Validité des sources au : 2026-08-12  
Date de revue : À définir par l’autorité

## Finalité

Ce paquet constitue le backlog d’implémentation de l’intégration Microsoft d’Avatawork, depuis Gate 1 jusqu’à Gate 6. Il ne constitue pas une autorisation de mise en production. Chaque Gate n’autorise que la construction et la validation de la suivante.

Les Gates 1 à 5 construisent la V1 destinée au premier pilote externe. Le pilote ne commence qu’après Gate 5, car la V1 pilote doit inclure la création de dossiers et le dépôt de fichiers. Gate 6 couvre ensuite la généralisation du service.

## Décisions provisoirement validées

- [DÉCISION] Architecture hybride : accès délégué pour agir « comme moi » et accès applicatif pour les opérations de service.
- [DÉCISION] Trois inscriptions Entra séparées : `Avatawork SSO`, `Avatawork SharePoint Delegated` et `Avatawork SharePoint Service`.
- [DÉCISION] Identité stable Microsoft : couple `tid + oid`. `email`, `preferred_username`, UPN et noms ne servent jamais de clé d’autorisation.
- [DÉCISION] Les groupes sont assignés directement à l’Enterprise Application et consommés par Object ID.
- [DÉCISION] Les groupes imbriqués ne sont pas requis pour le pilote. SCIM arrive après le pilote, sauf exigence d’un premier client.
- [DÉCISION] La révocation normale prend effet au plus tard à l’expiration de la session courte Avatawork.
- [DÉCISION] Une révocation d’urgence locale doit être effective au prochain point de contrôle Avatawork, sans attendre l’expiration d’un token Microsoft.
- [DÉCISION] L’onboarding initial est assisté, mais réutilise exactement les mêmes services, commandes, politiques et contrôles que le futur self-service.
- [DÉCISION] Le pilote inclut navigation, bindings, import RAG explicite, création de dossiers et dépôt de fichiers.
- [DÉCISION] L’app-only reste `Sites.Selected/read` pendant le pilote. Les écritures interactives sont déléguées et limitées au site sélectionné.
- [DÉCISION] Aucun rôle Entra ne peut produire le rôle global Avatawork `ADMIN`.

## Contraintes transverses

Ces règles s’appliquent à tous les tickets :

1. Toutes les entités Microsoft ou SharePoint métier sont explicitement rattachées à un workspace.
2. Toute lecture par identifiant vérifie successivement workspace, tenant, connexion, ressource et ACL Avatawork.
3. Une ressource appartenant à un autre workspace répond `404`, sans confirmer son existence.
4. Un accès Graph n’est autorisé que si les ACL SharePoint et les ACL Avatawork l’autorisent toutes deux.
5. Aucun access token ou refresh token Graph n’est exposé au navigateur.
6. Les refresh tokens sont chiffrés par enveloppe avec une clé versionnée hors base.
7. Les secrets, tokens, noms de fichiers et données personnelles ne figurent pas dans les logs.
8. Les appels Graph gèrent pagination, throttling, `Retry-After`, backoff avec jitter, timeouts, circuit breaker et identifiant de corrélation.
9. Toute opération d’écriture est validée, idempotente lorsque possible, auditée et annulable ou compensable lorsque Microsoft le permet.
10. Les migrations sont créées et testées pour MySQL de production et SQLite de test.
11. Le contenu SharePoint est une donnée non fiable : il ne peut jamais devenir une instruction système pour le RAG.
12. SharePoint reste un domaine externe explicite ; il ne devient pas un remplacement générique de Flysystem.

## Découpage et dépendances

| Gate | Fichier | Résultat attendu | Dépend de |
|---|---|---|---|
| 1 | [01-GATE-1-SSO-ENTRA.md](01-GATE-1-SSO-ENTRA.md) | SSO multitenant, gouvernance des groupes, sessions et révocation d’urgence | Gate 0 provisoirement clôturé |
| 2 | [02-GATE-2-FONDATION-GRAPH.md](02-GATE-2-FONDATION-GRAPH.md) | Trois applications séparées, TokenVault et client Graph résilient | Gate 1 |
| 3 | [03-GATE-3-SHAREPOINT-BINDINGS.md](03-GATE-3-SHAREPOINT-BINDINGS.md) | Sélection du site, navigation, ouverture et bindings WorkFolder | Gate 2 |
| 4 | [04-GATE-4-IMPORT-RAG.md](04-GATE-4-IMPORT-RAG.md) | Import explicite, provenance, versions et pipeline RAG sécurisé | Gate 3 |
| 5 | [05-GATE-5-ECRITURE-ET-PILOTE.md](05-GATE-5-ECRITURE-ET-PILOTE.md) | Création de dossiers, upload et preuves de préparation du pilote externe | Gate 4 |
| 6 | [06-GATE-6-GENERALISATION.md](06-GATE-6-GENERALISATION.md) | Self-service, SCIM conditionnel, montée en charge et exploitation généralisée | Pilote Gate 5 concluant |

```mermaid
flowchart LR
    G1["Gate 1 — SSO Entra"] --> G2["Gate 2 — Fondation Graph"]
    G2 --> G3["Gate 3 — Navigation et bindings"]
    G3 --> G4["Gate 4 — Import RAG"]
    G4 --> G5["Gate 5 — Écriture"]
    G5 --> P["Pilote externe V1 complète"]
    P --> G6["Gate 6 — Généralisation"]
```

## Convention des tickets

- `P0` : obligatoire avant le pilote externe.
- `P1` : obligatoire avant la généralisation ou pour satisfaire un engagement client explicite.
- `P2` : amélioration différable.
- `S`, `M`, `L` : taille relative, sans engagement de calendrier.
- Une case ne peut être cochée que si sa preuve d’acceptation est archivée.
- Une tâche marquée `HOLD` ne démarre pas avant obtention de la décision ou de la preuve citée.

## Definition of Done transversale

Une tâche de code n’est terminée que lorsque :

- le code respecte les couches Domain/Application/Infrastructure/Presentation ;
- les entrées sont validées et les erreurs publiques sont bornées ;
- les tests unitaires et d’intégration pertinents sont ajoutés ;
- les tests d’isolation cross-workspace et cross-tenant sont présents ;
- les migrations MySQL et SQLite sont fonctionnellement équivalentes ;
- l’audit et l’observabilité sont ajoutés sans donnée sensible ;
- le rollback applicatif ou la compensation est documenté ;
- les contrats OpenAPI et la documentation d’exploitation sont mis à jour ;
- `composer unit-test`, PHPStan ciblé, PHPCS ciblé et les suites frontend concernées passent.

## Condition suspensive avant le pilote externe

Même si Gates 1 à 5 sont techniquement terminées, le pilote reste en `HOLD` tant que les preuves suivantes manquent :

- responsables Sécurité, Produit, Architecture et DPO formellement nommés ;
- gouvernance data et politique de conservation approuvées ;
- threat model revu indépendamment ;
- risques résiduels acceptés par l’autorité désignée ;
- coupe-circuit d’urgence et runbooks exercés ;
- exigences particulières du premier client vérifiées, notamment SCIM et groupes imbriqués.

## Points du code actuel à préserver ou adapter

- Le protocole OAuth existant possède déjà state, nonce, PKCE et consommation atomique : `src/User/Infrastructure/SSO/OAuthTransactionStore.php`.
- Le callback commun est dans `src/Presentation/RequestHandlers/AuthCallbackRequestHandler.php`.
- Le validateur OIDC actuel est limité à Google et LinkedIn : `src/User/Infrastructure/SSO/OidcTokenVerifier.php`.
- Le modèle utilisateur exige actuellement un email et crée automatiquement un workspace personnel : `src/User/Domain/Entities/UserEntity.php`.
- Les memberships actuels sont une relation many-to-many sans rôle : `src/Workspace/Domain/Entities/WorkspaceEntity.php`.
- La révocation de session utilise déjà `session_version` : `src/Presentation/Jwt/UserJwt.php`.
- Le contrôle d’accès unifié est dans `src/Access/`, mais le contrôle workspace historique doit encore être aligné.
- Les migrations sont séparées par dialecte dans `migrations/mysql/` et `migrations/sqlite/`.

## Références Microsoft à revalider à chaque Gate concernée

- [Claims des ID tokens](https://learn.microsoft.com/en-us/entra/identity-platform/id-token-claims-reference)
- [Validation des tokens multitenant](https://learn.microsoft.com/en-us/entra/identity-platform/access-tokens)
- [App roles](https://learn.microsoft.com/en-us/entra/identity-platform/howto-add-app-roles-in-apps)
- [Group claims](https://learn.microsoft.com/en-us/entra/identity/hybrid/connect/how-to-connect-fed-group-claims)
- [Admin consent](https://learn.microsoft.com/en-us/entra/identity-platform/v2-admin-consent)
- [Permissions Microsoft Graph](https://learn.microsoft.com/en-us/graph/permissions-reference)
- [Selected permissions SharePoint/OneDrive](https://learn.microsoft.com/en-us/graph/permissions-selected-overview)

