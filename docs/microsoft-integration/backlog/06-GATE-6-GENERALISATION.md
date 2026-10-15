# Gate 6 — Généralisation multi-entreprise

## Résumé décisionnel

| Champ | Valeur |
|---|---|
| Niveau de décision | Généralisation contrôlée de l'intégration Microsoft |
| Statut | **HOLD** jusqu'à clôture de Gate 5 et succès documenté du pilote externe |
| Architecture | Architecture hybride : SSO Entra, Graph délégué pour les actions utilisateur et service applicatif `Sites.Selected/read` pour les traitements autorisés |
| Confiance | Moyenne — l'architecture est cadrée, mais les preuves du pilote et les exigences contractuelles des premiers clients restent à obtenir |
| Couverture des preuves | Non mesurée avant exécution du pilote |
| Inconnues bloquantes | Volumétrie réelle, SLO contractuels, exigences de résidence/rétention, besoin SCIM du premier client, modèle de support et capacité opérationnelle |
| Décisions humaines | Approbation formelle Sécurité, Produit, Architecture et DPO ; critères de généralisation ; SLO/RTO/RPO ; politique SCIM ; politique de rétention |
| Sources valides au | 12 août 2026 |

## Finalité et périmètre

Gate 6 transforme le parcours validé par le pilote en capacité exploitable par plusieurs entreprises externes. Elle ne change pas le modèle de sécurité retenu : chaque entreprise conserve sa gouvernance Entra et SharePoint ; Avatawork applique en plus ses propres ACL et son isolation par workspace.

Le pilote ne débute qu'après Gate 5. Gate 6 commence lorsque le rapport du pilote démontre que la connexion, la lecture, les bindings, l'import explicite et les écritures déléguées fonctionnent sans contournement des contrôles.

Cette gate couvre :

- l'analyse et la clôture du pilote ;
- l'onboarding self-service fondé sur les mêmes services métier que l'onboarding assisté ;
- l'industrialisation multi-tenant ;
- la gestion du cycle de vie des accès et, si nécessaire, SCIM ;
- la résilience, l'observabilité et le support ;
- la validation sécurité, conformité et exploitation avant généralisation.

Elle ne couvre pas :

- l'octroi de permissions Graph globales ;
- l'écriture app-only dans SharePoint ;
- la transformation de SharePoint en stockage générique Avatawork ;
- la synchronisation automatique exhaustive de bibliothèques ;
- le provisionnement implicite d'un workspace à partir d'un simple login Microsoft.

## Dépendances d'entrée

- Gate 1 : SSO tenant-specific, rattachement explicite au workspace, groupes assignés à l'application et révocation d'urgence.
- Gate 2 : deux voies Graph distinctes, coffre de jetons, résilience Graph et preuve `Sites.Selected`.
- Gate 3 : site, drive, dossier racine et bindings `WorkFolder` isolés par workspace.
- Gate 4 : import RAG explicite avec provenance, ACL et contrôles de contenu.
- Gate 5 : création de dossiers et dépôt de fichiers uniquement par accès délégué, puis pilote externe exécuté.
- Rapport de pilote approuvé et risques résiduels explicitement acceptés ou corrigés.

## Epic G6-A — Exploiter les preuves du pilote

| ID | Priorité | Taille | Backlog | Critères d'acceptation / preuve attendue |
|---|---:|---:|---|---|
| G6-A01 | P0 | M | Produire le rapport consolidé du pilote | Le rapport couvre sécurité, fonctionnalité, erreurs Graph, support, performance, audit, révocations et retours des administrateurs clients. |
| G6-A02 | P0 | M | Rejouer la matrice d'isolation sur au moins deux tenants externes | Aucune identité, ressource, métadonnée, jeton, binding, import ou opération d'un tenant/workspace n'est accessible depuis l'autre. |
| G6-A03 | P0 | S | Classer les incidents et écarts du pilote | Chaque écart possède sévérité, cause, propriétaire, décision et preuve de correction ou acceptation formelle. |
| G6-A04 | P0 | M | Corriger les risques bloquants | Aucun risque critique ou élevé non accepté ne subsiste avant l'ouverture générale. |
| G6-A05 | P0 | S | Tenir la revue de sortie du pilote | Sécurité, Produit, Architecture et DPO approuvent ou refusent explicitement le passage à la généralisation. |
| G6-A06 | P1 | S | Mesurer la friction d'onboarding et de consentement | Les étapes nécessitant un administrateur client, les abandons et les erreurs sont mesurés sans journaliser de données sensibles. |

## Epic G6-B — Industrialiser l'onboarding self-service

L'onboarding assisté et le futur self-service doivent invoquer les mêmes commandes applicatives, règles de validation, contrôles d'autorisation et événements d'audit. Le self-service n'est qu'une orchestration UI/API différente ; il ne crée pas une deuxième implémentation.

| ID | Priorité | Taille | Backlog | Critères d'acceptation / preuve attendue |
|---|---:|---:|---|---|
| G6-B01 | P0 | M | Formaliser la machine d'état d'onboarding | États explicites : `DRAFT`, `SSO_VERIFIED`, `CONSENT_PENDING`, `SITE_GRANT_PENDING`, `VALIDATING`, `ACTIVE`, `SUSPENDED`, `REVOKED`, `FAILED`. Transitions idempotentes et auditées. |
| G6-B02 | P0 | M | Exposer les commandes d'onboarding communes | L'assistance interne et le self-service utilisent les mêmes services pour créer, vérifier, activer, suspendre et révoquer une connexion. |
| G6-B03 | P0 | M | Créer l'assistant administrateur client | L'interface indique clairement qui doit consentir, accorder le site, assigner les groupes et valider le test de connexion. Aucun jeton Graph n'atteint le navigateur. |
| G6-B04 | P0 | S | Vérifier le domaine et le tenant attendus | L'activation échoue fermée si `tid`, issuer, configuration ou preuves d'administration ne correspondent pas à la connexion en cours. Un domaine seul ne prouve jamais l'identité du tenant. |
| G6-B05 | P0 | M | Automatiser le diagnostic sans fuite | Le diagnostic révèle l'étape défaillante et un identifiant de corrélation, sans noms de fichiers, jetons, secrets ou détails d'un autre workspace. |
| G6-B06 | P0 | S | Ajouter une validation humaine avant activation | Une personne autorisée dans le workspace confirme le site, le drive, le dossier racine, les rôles et les finalités avant `ACTIVE`. |
| G6-B07 | P1 | M | Ajouter reprise et expiration d'un onboarding incomplet | Un brouillon peut être repris ; les transactions OAuth et confirmations expirées sont invalidées ; les artefacts temporaires sont purgés. |
| G6-B08 | P1 | M | Ajouter une vue de santé des connexions | Affiche uniquement les statuts autorisés du tenant/workspace courant : SSO, consentement, site grant, credential, dernière vérification et actions requises. |
| G6-B09 | P1 | S | Documenter le parcours assisté | Le runbook suit exactement la même séquence et interdit toute modification directe de base ou tout contournement des contrôles. |

## Epic G6-C — Gouvernance des identités et SCIM

Décision pilote : groupes Entra assignés directement à l'Enterprise Application ; effet normal d'une révocation au plus tard à l'expiration de la session Avatawork ; révocation d'urgence locale immédiate. SCIM est différé, sauf exigence d'un premier client.

| ID | Priorité | Taille | Backlog | Critères d'acceptation / preuve attendue |
|---|---:|---:|---|---|
| G6-C01 | P0 | M | Revalider le modèle de groupes pour la généralisation | Le nombre de groupes, la taille des tenants, les claims effectivement émis et les cas d'overage sont testés ; la résolution de groupes reste fail-closed. |
| G6-C02 | P0 | M | Industrialiser les revues d'accès | Chaque entreprise peut identifier ses mappings groupe→rôle, les membres actifs Avatawork et les connexions SharePoint ; une revue périodique produit une preuve auditable. |
| G6-C03 | P0 | S | Tester la révocation normale et d'urgence à l'échelle | La révocation normale prend effet au plus tard à l'expiration de session ; l'urgence invalide sessions, versions d'autorisation et jobs non démarrés au prochain point de contrôle Avatawork. |
| G6-C04 | P0 conditionnel | L | Implémenter SCIM si exigé par un premier client | Devient P0 avant ce client. Provisionnement, désactivation, groupes, idempotence, filtrage, secrets SCIM, audit et tests de suppression sont couverts. |
| G6-C05 | P1 | M | Concevoir SCIM pour la généralisation | Spécification compatible multi-tenant, mapping d'identités `tid + oid`, stratégie de rapprochement sans email comme clé d'autorisation et gestion des conflits. |
| G6-C06 | P1 | M | Implémenter SCIM après décision | Activation par tenant, jeton dédié rotatif ou authentification plus forte disponible, filtrage strict par connexion et journal d'audit. |
| G6-C07 | P1 | S | Définir les règles comptes invités/B2B | L'entreprise décide des catégories d'utilisateurs admises ; Avatawork valide toujours le `tid` attendu et n'infère aucun droit d'une adresse email. |

## Epic G6-D — Résilience, capacité et performance

Les seuils ne sont pas inventés dans ce backlog. Ils doivent être établis à partir des mesures du pilote, approuvés comme SLO et testés avant ouverture générale.

| ID | Priorité | Taille | Backlog | Critères d'acceptation / preuve attendue |
|---|---:|---:|---|---|
| G6-D01 | P0 | M | Définir SLI, SLO et budgets d'erreur | Disponibilité, latence, succès OAuth, succès Graph, fraîcheur des jobs, erreurs d'import et taux d'écriture ont définitions, seuils et propriétaires approuvés. |
| G6-D02 | P0 | M | Exécuter des tests de charge multi-tenant | Les volumes approuvés de tenants, workspaces, navigations, imports et uploads respectent les SLO sans famine d'un tenant par un autre. |
| G6-D03 | P0 | M | Implémenter quotas et équité par tenant/workspace | Limites de concurrence, files et budgets Graph empêchent un client de monopoliser les workers ou de déclencher une cascade de throttling. |
| G6-D04 | P0 | M | Valider le comportement en throttling prolongé | Respect de `Retry-After`, backoff avec jitter, file différée, circuit breaker et messages exploitables ; aucune boucle de retry illimitée. |
| G6-D05 | P0 | S | Définir et tester RTO/RPO | Valeurs approuvées, sauvegardes chiffrées, restauration testée et distinction claire entre métadonnées Avatawork et contenu détenu par SharePoint. |
| G6-D06 | P0 | M | Tester les défaillances des dépendances | Graph, Entra, coffre de clés, base, queue et stockage RAG sont injectés en panne ; l'application se dégrade sans fuite ni contournement d'autorisation. |
| G6-D07 | P1 | M | Optimiser caches et pagination | Cache uniquement de données autorisées, clés incluant tenant/workspace/connexion, TTL documenté, invalidation sur révocation et bornes de pagination. |
| G6-D08 | P1 | M | Tester les migrations MySQL et SQLite | Migration avant/arrière selon politique, données réalistes, contraintes uniques et compatibilité de la suite de tests SQLite démontrées. |

## Epic G6-E — Sécurité, confidentialité et conformité

| ID | Priorité | Taille | Backlog | Critères d'acceptation / preuve attendue |
|---|---:|---:|---|---|
| G6-E01 | P0 | M | Actualiser le threat model après pilote | Confusion de tenant, substitution/replay de jeton, accès croisé, permissions excessives, SSRF, fuite de métadonnées, liens périmés et révocations y figurent avec contrôles et propriétaires. |
| G6-E02 | P0 | L | Réaliser une revue de sécurité indépendante | Le périmètre inclut OIDC, PKCE, coffre de jetons, endpoints Graph, uploads, ACL RAG, contrôle multi-workspace et console d'administration. Les constats bloquants sont clôturés. |
| G6-E03 | P0 | M | Finaliser DPIA/registre et finalités | Le DPO approuve les catégories de données, finalités, bases, sous-traitants, transferts, durées, droits des personnes et responsabilités client/Avatawork. |
| G6-E04 | P0 | M | Valider minimisation et rétention | Les métadonnées SharePoint, audits, refresh tokens, imports RAG et sauvegardes ont une durée, une purge vérifiable et une justification. |
| G6-E05 | P0 | M | Vérifier les journaux et traces | Tests automatisés et inspection démontrent l'absence de tokens, secrets, cookies, URL d'upload, contenu, noms de fichiers non nécessaires et données d'un autre workspace. |
| G6-E06 | P0 | S | Prouver le moindre privilège Microsoft | Les trois inscriptions restent séparées ; aucune permission globale ; service en `Sites.Selected/read` ; écritures seulement déléguées et limitées au site accordé. |
| G6-E07 | P0 | M | Définir le cycle de vie cryptographique | Propriétaires, rotation, révocation, certificats/identité fédérée/coffre, clés d'enveloppe, alertes d'expiration et procédure de compromission sont testés. |
| G6-E08 | P0 | M | Tester suppression et restitution par entreprise | Déconnexion, révocation, purge des credentials, suppression des bindings, devenir des imports et conservation légale sont prévisibles et auditables. |
| G6-E09 | P1 | S | Préparer les preuves clients | Dossier partageable : architecture, permissions, flux de données, responsabilités, contrôles, résultats de tests et limites connues, sans divulguer de secrets internes. |

## Epic G6-F — Exploitation, observabilité et support

| ID | Priorité | Taille | Backlog | Critères d'acceptation / preuve attendue |
|---|---:|---:|---|---|
| G6-F01 | P0 | M | Construire les tableaux de bord opérationnels | Métriques par opération et agrégats par tenant pseudonymisé : OAuth, Graph, throttling, circuit breaker, import, upload, révocation et files. |
| G6-F02 | P0 | M | Définir alertes et astreinte | Seuils liés aux SLO, destinataires, escalade, heures de couverture et runbooks approuvés ; tests d'alerte réalisés. |
| G6-F03 | P0 | M | Créer les runbooks d'incident | Tenant compromis, secret/certificat compromis, permission de site révoquée, Graph indisponible, import malveillant, fuite suspectée et erreur d'isolation sont couverts. |
| G6-F04 | P0 | S | Garantir un support sans accès excessif | Outils de diagnostic minimisés, accès support temporaire et audité, séparation des rôles et absence d'usurpation silencieuse. |
| G6-F05 | P0 | M | Tester suspension et kill switches | Suspension tenant/workspace/connexion, arrêt app-only, arrêt délégué, arrêt import et arrêt écriture sont indépendants, audités et réversibles. |
| G6-F06 | P0 | S | Définir la communication d'incident client | Contacts, délais contractuels, contenus minimaux, validation juridique/DPO et conservation des preuves sont établis. |
| G6-F07 | P1 | M | Automatiser les contrôles de dérive | Détecte changement de permissions, perte de site grant, expiration de credential, incohérence de tenant, configuration orpheline et échec récurrent. |
| G6-F08 | P1 | S | Organiser les revues opérationnelles | Revue périodique des accès, credentials, permissions de site, imports, erreurs, quotas et exceptions avec actions tracées. |

## Epic G6-G — Gouvernance produit et déploiement généralisé

| ID | Priorité | Taille | Backlog | Critères d'acceptation / preuve attendue |
|---|---:|---:|---|---|
| G6-G01 | P0 | S | Nommer formellement les responsables | Sécurité, Produit, Architecture et DPO sont nommés avant le pilote externe ; leurs responsabilités et suppléances restent effectives pour la généralisation. |
| G6-G02 | P0 | M | Définir les entitlements et limites produit | Les capacités lecture, import, création de dossier et upload sont activables séparément par tenant/workspace et ne modifient jamais les autorisations Microsoft. |
| G6-G03 | P0 | S | Formaliser les prérequis client | Licences, rôles administratifs, consentements, groupes assignés, site grant, support et responsabilités sont explicites dans l'onboarding. |
| G6-G04 | P0 | M | Déployer progressivement par cohortes | Feature flags serveur, liste d'autorisation, critères de promotion et rollback permettent d'arrêter une cohorte sans affecter les autres. |
| G6-G05 | P0 | S | Définir le processus d'exception | Toute demande de permission plus large ou d'écriture app-only déclenche une nouvelle décision d'architecture et de risque ; aucune extension silencieuse. |
| G6-G06 | P0 | M | Préparer le plan de retrait | Révocation Entra/SharePoint, purge des jetons, arrêt des jobs, suppression/export selon contrat, conservation d'audit et communication client sont testés. |
| G6-G07 | P1 | M | Créer le catalogue de compatibilité tenant | Documente politiques Conditional Access, MFA, invités, groupes, restrictions de consentement et cas non supportés observés, avec preuves de test. |
| G6-G08 | P1 | S | Publier la documentation administrateur | Guide tenant-specific pour les trois applications, groupes, consentements, site grants, révocation, diagnostic et responsabilités. |

## Epic G6-H — Validation de généralisation

| ID | Priorité | Taille | Backlog | Critères d'acceptation / preuve attendue |
|---|---:|---:|---|---|
| G6-H01 | P0 | L | Exécuter la suite end-to-end multi-tenant | SSO, changement de workspace, browse, bind, open, import, create folder, upload, refresh, logout, révocation et réactivation sont testés sur plusieurs tenants. |
| G6-H02 | P0 | M | Tester toutes les frontières d'autorisation | Chaque route et chaque job prouve membership, rôle, workspace, tenant, connexion, site, drive, dossier et capacité active. |
| G6-H03 | P0 | M | Tester les cycles de vie longs | Refresh token expiré/révoqué, compte désactivé, groupe retiré, site grant révoqué, lien déplacé, eTag modifié et credential roté produisent les états attendus. |
| G6-H04 | P0 | M | Tester concurrence et idempotence | Doubles callbacks, doubles imports/uploads, retries de queue, confirmation expirée et réponse Graph ambiguë n'entraînent ni doublon ni écrasement silencieux. |
| G6-H05 | P0 | M | Vérifier les preuves de conformité | Audit, purge, restauration, revue d'accès, incident simulé, rotation, retrait client et absence de données sensibles dans les logs sont démontrés. |
| G6-H06 | P0 | S | Produire le dossier de décision final | Résultats, écarts, risques résiduels, limites, coûts opérationnels et signatures des responsables sont réunis dans une preuve versionnée. |

## Interfaces et composants probables

Nouveaux composants possibles, à confirmer lors de la conception détaillée :

- `MicrosoftOnboardingWorkflow` et ses commandes idempotentes ;
- `TenantConnectionHealthService` ;
- `TenantCapabilityPolicy` pour les entitlements par workspace ;
- `EmergencyAccessRevocationService` enrichi de contrôles par tenant/connexion ;
- `MicrosoftAccessReviewService` ;
- `ScimProvisioningService`, `ScimUserController` et `ScimGroupController` si G6-C04/C06 est déclenché ;
- `GraphTenantQuotaManager` et ordonnanceur équitable ;
- `MicrosoftConfigurationDriftDetector` ;
- dashboards, alertes et commandes de diagnostic sans secrets ;
- outils de retrait/purge client et rapports de preuve.

Les namespaces et chemins exacts doivent respecter la structure DDD existante identifiée dans les gates précédentes. Aucun contrôleur ne doit appeler directement Microsoft Graph ni manipuler un refresh token en clair.

## Contrats API probables

| Méthode et route | Permission Avatawork | Usage | Réponses importantes |
|---|---|---|---|
| `POST /api/workspaces/{workspaceId}/microsoft/onboarding` | Administrateur workspace | Démarrer/reprendre l'onboarding | `201`, `200`, `403`, `409 TENANT_ALREADY_BOUND` |
| `GET /api/workspaces/{workspaceId}/microsoft/onboarding/status` | Administrateur workspace | État et actions requises | `200`, `403`, `404` |
| `POST /api/workspaces/{workspaceId}/microsoft/onboarding/activate` | Administrateur workspace + contrôle plateforme défini | Activer après preuves | `200`, `409 PREREQUISITE_MISSING`, `422 VALIDATION_FAILED` |
| `POST /api/workspaces/{workspaceId}/microsoft/suspend` | Administrateur autorisé | Suspension contrôlée | `202`, `403`, `409` |
| `POST /api/admin/microsoft/emergency-revoke` | Rôle plateforme restreint + MFA/step-up | Révocation immédiate locale ciblée | `202`, `403`, `404`, `409` |
| `GET /api/workspaces/{workspaceId}/microsoft/health` | Administrateur workspace | Santé minimisée de la connexion | `200`, `403`, `404` |
| `POST /scim/v2/Users` et routes SCIM associées | Credential SCIM propre au tenant | Provisionnement conditionnel | Codes SCIM 2.0, erreurs sans fuite inter-tenant |

Tous les endpoints :

- résolvent le workspace depuis la route puis vérifient l'appartenance active ;
- chargent uniquement des connexions portant ce `workspace_id` ;
- valident le tenant attendu avant toute action Microsoft ;
- utilisent une idempotency key pour toute mutation rejouable ;
- émettent un audit avec identifiant de corrélation et données minimales ;
- ne renvoient jamais token, secret, assertion, URL d'upload ou détail d'un autre tenant.

## Tests non négociables

- isolation complète workspace A/tenant A contre workspace B/tenant B ;
- groupe retiré, compte désactivé et révocation d'urgence pendant une session active ;
- permission `Sites.Selected` absente, réduite ou révoquée ;
- consentement et site grant accordés au mauvais tenant ;
- throttling prolongé, panne Graph et circuit breaker ouvert ;
- refresh token révoqué et rotation simultanée d'une clé d'enveloppe ;
- upload interrompu, reprise, conflit et issue Graph inconnue ;
- import dont l'eTag change avant ou pendant la lecture ;
- migration MySQL de production et SQLite de test ;
- purge d'un tenant sans effet sur les autres ;
- aucune donnée sensible ou métadonnée interdite dans logs, traces, métriques et tickets support ;
- SCIM multi-tenant, si activé, avec désactivation, idempotence et tentative de substitution de tenant.

## Critères d'entrée

- toutes les Gates 1 à 5 sont techniquement clôturées ;
- le pilote externe après Gate 5 a été exécuté ;
- le rapport G6-A01 existe ;
- les responsables Sécurité, Produit, Architecture et DPO sont formellement nommés ;
- aucune dérogation de permission Microsoft n'a été introduite sans décision explicite.

## Critères de sortie

- [ ] Rapport pilote approuvé et risques bloquants clôturés.
- [ ] Onboarding assisté et self-service utilisent les mêmes services et contrôles.
- [ ] Isolation démontrée sur plusieurs tenants et workspaces.
- [ ] SLO, quotas, RTO/RPO, alertes et runbooks sont approuvés et testés.
- [ ] Revue sécurité indépendante et décisions DPO clôturées.
- [ ] Rotation, révocation, retrait client et restauration sont testés.
- [ ] Gouvernance des groupes validée ; SCIM livré si exigé par un premier client.
- [ ] Permissions Microsoft inchangées : aucune permission globale, app-only en lecture seule.
- [ ] Déploiement progressif et rollback par cohorte testés.
- [ ] Sécurité, Produit, Architecture et DPO signent la décision de généralisation.

## Décision de sortie

- **GO généralisation** : toutes les preuves P0 sont disponibles et les risques résiduels sont acceptés par leurs propriétaires formels.
- **HOLD** : preuve incomplète, seuil non approuvé, incident pilote non clôturé ou dépendance client encore inconnue.
- **NO-GO** : isolation non démontrée, contrôle de révocation insuffisant, fuite de données/secrets, permission Microsoft excessive ou incapacité opérationnelle majeure.

## Rollback et réversibilité

- arrêter l'ouverture de nouvelles cohortes ;
- suspendre une connexion, un tenant, un workspace ou une capacité sans supprimer les preuves ;
- désactiver indépendamment app-only, delegated, imports et écritures ;
- révoquer les credentials et permissions de site ;
- purger les jetons et jobs conformément à la politique ;
- conserver les audits selon la décision DPO et contractuelle ;
- revenir à l'onboarding assisté utilisant les mêmes services si le self-service est suspendu.

## Décisions humaines restant à prendre

1. Quels SLO, quotas, RTO et RPO sont commercialement et opérationnellement soutenables ?
2. Le premier client exige-t-il SCIM avant son onboarding, et avec quels objets/groupes ?
3. Quelles durées de rétention et règles de suppression s'appliquent aux imports RAG, métadonnées, audits et sauvegardes ?
4. Quelles cohortes et quels critères quantitatifs autorisent le passage d'une ouverture limitée à la généralisation ?
5. Quel modèle de support, d'astreinte et de communication d'incident est contractualisé ?

