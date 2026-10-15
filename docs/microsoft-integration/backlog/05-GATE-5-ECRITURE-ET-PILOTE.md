# Gate 5 — Écriture SharePoint et préparation du pilote externe

Statut d’entrée : Gate 4 validée  
Statut de sortie attendu : GO vers pilote externe contrôlé, ou HOLD si les signataires/preuves manquent  
Priorité : P0  
Portée : création de dossiers et dépôt de fichiers ; aucune suppression SharePoint dans la V1 pilote

## Objectif

Permettre à un utilisateur autorisé de créer un dossier et de déposer un fichier dans le dossier SharePoint lié à un WorkFolder, en mode délégué, dans l’intersection :

```text
permission Avatawork
∩ membership du workspace
∩ application Delegated accordée au site avec rôle write
∩ permissions SharePoint de l’utilisateur
∩ politique locale d’écriture
```

Le mode Service reste `Sites.Selected/read` et doit être techniquement incapable d’écrire pendant le pilote.

## Hors périmètre du pilote

- Suppression de fichiers ou dossiers SharePoint.
- Déplacement ou renommage de ressources SharePoint existantes.
- Écrasement automatique d’un fichier existant.
- Écriture app-only en arrière-plan.
- Création ou suppression de bibliothèques.
- Modification d’ACL SharePoint depuis Avatawork.

Toute extension de ce périmètre exige un ADR et une nouvelle analyse de permissions.

## Epic G5-A — Politique et modèle d’écriture

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G5-A01 | P0 | M | Créer `SharePointWritePolicy` distinguant actions autorisées/interdites, mode, rôle Avatawork et cible | Gate 4 | Création dossier et upload autorisés ; delete/move/rename/permission management refusés |
| G5-A02 | P0 | M | Exiger le mode `DELEGATED` pour toute écriture pilote | G5-A01 | Tout contexte Service échoue localement avant Graph |
| G5-A03 | P0 | M | Exiger `WORK_FOLDER_EDIT` et membership actif ; définir si seul `editor/manager` peut écrire | G5-A01 | Matrice de rôle approuvée et tests par rôle |
| G5-A04 | P0 | M | Limiter les écritures au site, drive et dossier racine du binding actif | G5-A01 | Impossible d’écrire hors racine par ID, chemin ou parent forgé |
| G5-A05 | P0 | M | Créer `SharePointWriteOperationEntity` workspace-scoped avec type, cible, idempotency key, état et références résultat | G5-A01 | Une opération est attribuable et rejouable sans doublon silencieux |
| G5-A06 | P0 | M | Définir états `PENDING`, `AUTHORIZED`, `RUNNING`, `SUCCEEDED`, `CONFLICT`, `FAILED`, `CANCELLED`, `UNKNOWN_OUTCOME` | G5-A05 | Toute ambiguïté réseau après écriture devient `UNKNOWN_OUTCOME`, jamais succès supposé |
| G5-A07 | P0 | M | Conserver item ID, eTag, hash, webUrl et parent du résultat sans contenu dans l’audit | G5-A05 | Résultat vérifiable et ouvrable dans SharePoint |

## Epic G5-B — Prévisualisation et confirmation

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G5-B01 | P0 | M | Créer commande de prévisualisation déterministe avant écriture | G5-A | Retourne action, destination, nom, taille et conflit connu |
| G5-B02 | P0 | M | Émettre un confirmation token opaque, court, usage unique, lié à acteur/workspace/binding/action/hash | G5-B01 | Token d’un autre acteur, workspace ou payload est rejeté |
| G5-B03 | P0 | M | Exiger confirmation explicite pour dossier et fichier | G5-B02 | Aucun POST final sans token de confirmation valide |
| G5-B04 | P0 | M | Revalider toutes les permissions au moment de l’exécution, sans faire confiance à la prévisualisation | G5-B03 | Retrait de droit entre preview et write bloque l’action |
| G5-B05 | P0 | M | Consommer atomiquement confirmation token et idempotency key | G5-B02/B03 | Double soumission ne produit pas deux ressources |

## Epic G5-C — Création de dossiers

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G5-C01 | P0 | M | Définir `CreateSharePointFolderCommand` avec parent item ID, nom et idempotency key | G5-B | Aucun chemin libre ou URL cible accepté |
| G5-C02 | P0 | M | Valider nom selon règles Microsoft et politique Avatawork ; refuser noms réservés et caractères invalides | G5-C01 | Table de cas limites testée |
| G5-C03 | P0 | M | Vérifier parent dossier, racine du binding et eTag/état attendu si disponible | G5-C01 | Parent fichier, externe ou stale refusé |
| G5-C04 | P0 | M | Appeler Graph en délégué avec comportement de conflit explicite | G5-C01 | Dossier existant ne provoque ni écrasement ni renommage silencieux |
| G5-C05 | P0 | M | En cas de timeout ambigu, rechercher le résultat par la stratégie d’idempotence avant retry | G5-C04 | Aucun doublon après réponse perdue |
| G5-C06 | P0 | M | Persister item ID, eTag et webUrl, puis auditer l’action | G5-C04 | L’utilisateur peut ouvrir le dossier créé |
| G5-C07 | P0 | M | Vérifier coupe-circuit avant autorisation, avant appel et avant tout retry | G5-C04 | Révocation pendant backoff empêche le retry |

## Epic G5-D — Dépôt de fichiers

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G5-D01 | P0 | M | Définir `UploadSharePointFileCommand` avec source interne, parent item ID, nom, hash et idempotency key | G5-B | Fichier source appartient au même workspace/WorkFolder |
| G5-D02 | P0 | M | Revalider ACL Avatawork, binding, parent, credential et droits délégués au moment de l’upload | G5-D01 | Retrait de droit bloque avant envoi |
| G5-D03 | P0 | M | Valider taille, MIME, extension, nom et politique de contenu avant l’envoi | G5-D01 | Aucun fichier hors politique envoyé à Graph |
| G5-D04 | P0 | M | Implémenter upload simple pour les tailles compatibles selon la documentation Graph courante | G5-D01 | Réponse validée, hash/eTag/item ID persistés |
| G5-D05 | P0 | L | Implémenter upload session pour fichiers volumineux avec chunks, reprise, expiration et progression | G5-D01 | Reprise après interruption sans recommencer ni dupliquer |
| G5-D06 | P0 | M | Ne jamais journaliser l’upload URL temporaire ni la retourner au navigateur | G5-D05 | Inspection logs/traces/erreurs réussie |
| G5-D07 | P0 | M | Implémenter comportement de conflit `fail` par défaut ; overwrite absent du pilote | G5-D04/D05 | Fichier existant produit `409 SHAREPOINT_NAME_CONFLICT` |
| G5-D08 | P0 | M | Gérer timeout ambigu par vérification du résultat avant retry | G5-D04/D05 | État `UNKNOWN_OUTCOME` si la vérification ne conclut pas |
| G5-D09 | P0 | M | Annuler proprement une upload session si l’utilisateur ou le coupe-circuit annule | G5-D05 | Aucun chunk suivant envoyé après annulation |
| G5-D10 | P0 | M | Persister item ID, eTag, hash, webUrl, parent et date de modification | G5-D04/D05 | Résultat traçable et cohérent avec Graph |

## Epic G5-E — Résilience, concurrence et intégrité

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G5-E01 | P0 | M | Interdire le retry automatique des écritures sans preuve d’idempotence | G5-C/D | Client Graph n’applique pas la politique GET aux POST/PUT non sûrs |
| G5-E02 | P0 | M | Utiliser eTag/`If-Match` lorsque l’opération cible une ressource existante | G5-A | Conflit concurrent explicite ; aucun lost update |
| G5-E03 | P0 | M | Protéger les opérations concurrentes par idempotency key et verrou logique borné | G5-A05 | Deux workers ne réalisent pas deux fois l’action |
| G5-E04 | P0 | M | Ajouter compensation uniquement lorsqu’elle est sûre et approuvée | G5-A06 | Aucune suppression automatique dangereuse pour « rollback » |
| G5-E05 | P0 | M | Documenter traitement manuel des `UNKNOWN_OUTCOME` | G5-A06 | Runbook permet de vérifier et réconcilier sans doublon |
| G5-E06 | P0 | M | Partitionner quotas, files, caches et circuit breakers par tenant/workspace | G5-C/D | Une saturation client n’empêche pas les autres tenants |
| G5-E07 | P0 | M | Contrôler la révocation d’urgence à chaque chunk ou étape externe | G5-D05 | Plus aucun chunk après le prochain point de contrôle |

## Epic G5-F — API et UI d’écriture

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G5-F01 | P0 | M | Route preview création dossier | G5-B/C | OpenAPI, permission, payload et erreurs documentés |
| G5-F02 | P0 | M | Route confirm création dossier | G5-C | `201` résultat ou erreurs typées ; idempotency key obligatoire |
| G5-F03 | P0 | M | Route preview upload fichier | G5-B/D | Source interne et destination validées |
| G5-F04 | P0 | M | Route confirm upload et route progression/annulation | G5-D | Aucun token Microsoft ou upload URL exposé |
| G5-F05 | P0 | L | UI création dossier avec destination et confirmation | G5-F01/F02 | États conflit, permission, révocation et erreur réseau couverts |
| G5-F06 | P0 | L | UI dépôt fichier avec validation, progression, reprise et confirmation | G5-F03/F04 | Fermeture/réouverture retrouve une opération autorisée sans secret client |
| G5-F07 | P0 | M | Feature flag d’écriture workspace-scoped distinct du browsing/import | G5-F | Coupe l’écriture sans désactiver lecture et ouverture |
| G5-F08 | P0 | S | Ne pas créer de route DELETE/MOVE/RENAME dans le pilote | G5-A | OpenAPI ne contient aucune opération hors périmètre |

## Epic G5-G — Audit et observabilité

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G5-G01 | P0 | M | Auditer preview, confirmation, succès, conflit, annulation, échec et résultat inconnu | G5-C/D | Audit pseudonymisé sans contenu/nom/upload URL |
| G5-G02 | P0 | M | Métriques par type d’action, état, tenant pseudonymisé, octets, chunks et durée | G5-C/D | Cardinalité bornée et aucune PII |
| G5-G03 | P0 | M | Alerter sur échecs répétés, unknown outcomes, refus cross-workspace et tentatives Service write | G5-G01/G02 | Alertes et runbooks exercés |
| G5-G04 | P0 | M | Ajouter tableau de diagnostic manager sans données sensibles | G5-F/G | État visible sans stack trace, token ou URL temporaire |

## Epic G5-H — Tests d’écriture

| ID | P | Taille | Tâche et livrable | Dépend de | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G5-H01 | P0 | L | Tester création dossier succès, nom invalide, conflit et parent incorrect | G5-C | Tous les cas produisent le résultat attendu |
| G5-H02 | P0 | L | Tester upload simple et session, interruption, reprise, expiration et annulation | G5-D | Aucun fichier incomplet déclaré réussi |
| G5-H03 | P0 | M | Tester utilisateur Avatawork autorisé mais SharePoint refusé | G5-C/D | Graph refuse et Avatawork ne contourne pas |
| G5-H04 | P0 | M | Tester utilisateur SharePoint autorisé mais ACL Avatawork absente | G5-C/D | Requête bloquée avant Graph |
| G5-H05 | P0 | M | Tester tentative d’écriture Service | G5-A02 | Refus local et alerte sécurité |
| G5-H06 | P0 | L | Tester double soumission, concurrence, timeout avant/après acceptation et réponse perdue | G5-E | Pas de doublon silencieux ; `UNKNOWN_OUTCOME` si nécessaire |
| G5-H07 | P0 | M | Tester retrait du grant, expiration du refresh token et révocation locale entre preview et write | G5-B/C/D | Aucune écriture si le contrôle final échoue |
| G5-H08 | P0 | L | Tester révocation d’urgence pendant upload multi-chunks | G5-D/E | Aucun chunk après le point de contrôle suivant |
| G5-H09 | P0 | M | Tester sortie de racine, IDs d’un autre drive/site/workspace/tenant | G5-A/C/D | `404` ou refus borné sans fuite de métadonnées |
| G5-H10 | P0 | M | Tester redaction logs/traces/audit | G5-G | Aucun contenu, nom, URL d’upload, token ou secret |
| G5-H11 | P0 | M | Régression lecture, navigation, binding et import | Tous G5 | Ajouter l’écriture ne change pas les garanties Gates 1 à 4 |

## Epic G5-I — Préparation formelle du pilote externe

Ces tâches sont des conditions suspensives. Elles ne peuvent pas être déclarées terminées uniquement par l’équipe de développement.

| ID | P | Taille | Tâche et livrable | Propriétaire attendu | Preuve d’acceptation |
|---|---:|---:|---|---|---|
| G5-I01 | P0 | HOLD | Nommer formellement les responsables Sécurité, Produit, Architecture et DPO | Direction/autorité | Noms, rôles et responsabilités archivés |
| G5-I02 | P0 | HOLD | Faire approuver la gouvernance data, la conservation et la suppression | DPO + Produit | Décision signée, portée et exceptions |
| G5-I03 | P0 | HOLD | Faire revoir indépendamment le threat model et les tests | Sécurité indépendante | Rapport, écarts et remédiations clôturés/acceptés |
| G5-I04 | P0 | HOLD | Accepter les risques résiduels | Autorité désignée | Registre de risques signé |
| G5-I05 | P0 | M | Vérifier exigences du premier client : SCIM, groupes imbriqués, résidence, DPA, restrictions de consentement | Produit + DPO + client | Questionnaire et décisions ; SCIM promu en P0 si exigé |
| G5-I06 | P0 | M | Créer allowlist du pilote par tenant, workspace, site et utilisateurs/groupes | Produit + Architecture | Aucune autre entreprise n’accède aux features |
| G5-I07 | P0 | M | Définir métriques, guardrails et seuils d’arrêt du pilote | Produit + Sécurité | Seuils approuvés avant activation, sans valeurs inventées |
| G5-I08 | P0 | M | Préparer runbooks : révocation, incident token, permission retirée, malware, unknown write, panne Graph | Architecture + Sécurité | Exercice hors production archivé |
| G5-I09 | P0 | M | Tester backup/restauration des métadonnées, TokenVault, bindings et provenance | Architecture | RTO/RPO mesurés et soumis à approbation |
| G5-I10 | P0 | M | Effectuer rotation des credentials et coupe-circuit complet | Sécurité + Architecture | Aucun accès persistant après exercice |
| G5-I11 | P0 | M | Vérifier contrats Microsoft, DPA, support et responsabilités client/Avatawork | DPO/Juridique | Validation juridique ; aucune conclusion automatique de ce backlog |
| G5-I12 | P0 | M | Préparer support, communication incident et procédure de recours client | Produit + Sécurité | Contacts et escalades testés |
| G5-I13 | P0 | M | Produire le dossier GO/HOLD/NO-GO du pilote | Responsables nommés | Toutes les preuves Gates 1 à 5 reliées et revues |

## Critères techniques de sortie Gate 5

- [ ] Un utilisateur autorisé crée un dossier dans la racine liée.
- [ ] Un utilisateur autorisé dépose un petit et un gros fichier.
- [ ] Chaque résultat conserve item ID, eTag, hash et webUrl.
- [ ] Le mode Service ne peut pas écrire.
- [ ] Un conflit n’écrase ni ne renomme silencieusement.
- [ ] Une double soumission ou réponse perdue ne crée pas de doublon silencieux.
- [ ] L’écriture est revalidée après preview et juste avant Graph.
- [ ] La révocation d’urgence arrête les nouvelles opérations et le chunk suivant.
- [ ] Aucun endpoint de suppression, déplacement ou renommage n’est exposé.
- [ ] Aucun token, contenu, nom de fichier ou upload URL n’est journalisé.
- [ ] Toutes les garanties des Gates précédentes restent vertes.

## Décision de lancement du pilote

- Si G5-I01 à G5-I13 sont satisfaites et les risques acceptés : `GO vers pilote externe contrôlé`.
- Si le code est terminé mais une validation ou un signataire manque : `HOLD avant pilote externe`.
- Si un risque dur ou une permission excessive persiste : `NO-GO` pour l’option concernée.

## Rollback et arrêt d’urgence

1. Désactiver le feature flag d’écriture du workspace.
2. Suspendre la connexion SharePoint et incrémenter les versions d’autorisation.
3. Arrêter les nouvelles opérations et uploads en cours au prochain point de contrôle.
4. Révoquer/détruire les credentials délégués si nécessaire.
5. Retirer les grants Selected `write` de l’application Delegated.
6. Conserver les opérations `UNKNOWN_OUTCOME` pour réconciliation manuelle.
7. Ne jamais compenser automatiquement par une suppression SharePoint sans décision humaine.

