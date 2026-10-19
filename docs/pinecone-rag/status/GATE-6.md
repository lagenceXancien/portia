# Gate 6 — État

Gate courante : 6 — validation, sécurité et exploitation

## Tickets terminés

- P6-TEST-01 : isolation workspace/tenant, mauvais Assistant, filtre obligatoire, résultat hors scope, ACL/binding et révocation en session.
- P6-TEST-02 : timeout, 429, `Retry-After`, backoff, upload interrompu, résultat ambigu, reprise, réconciliation et circuit breaker.
- P6-TEST-03 : doublon, eTag changé, stale/déplacement, retrait, suppression workspace pré-cascade et retrait entreprise borné au tenant local.
- P6-TEST-04 : injection documentaire marquée non fiable, citations locales, abstention et absence de contenu/secret/identifiants bruts dans les logs de rejet.
- P6-TEVV-01 : fixture synthétique non sensible, évaluateur reproductible et baseline `simulated_fake`.
- P6-DOC-01 : OpenAPI, guides développeur/administrateur, incident, rotation, déconnexion/suppression et exploitation.
- P6-EXIT-01 : port de suppression d'Assistant, service de cycle de vie et procédure de sortie/réindexation.
- P6-SUPPLY-01 : `league/commonmark` 2.8.2 remplacé par 2.10.0 ; audit Composer ramené de 6 avis à 0.
- P6-VISUAL-QA-01 : validation authentifiée front/backend des vues Pinecone et AX Brain, avec correction des codes techniques exposés et du commutateur administrateur.

## En cours

- Aucun travail local automatisable Gate 6 restant.

## HOLD

- Compte Pinecone, plan Standard et clé dédiée dans le gestionnaire de secrets.
- Confirmation contractuelle de la région/résidence ; conflit documentaire `eu` / stockage GCS `us-central1` non levé.
- Corpus non sensible et questions/réponses métier ; benchmark Pinecone réel coût/latence/fraîcheur.
- Accord DPO/RSSI avant tout document client sensible.
- Exercice de suppression/rétention et de sortie avec preuves fournisseur.
- Triage/réduction des 65 alertes PHPMD avant revue pilote.

## Décisions restantes

- Seuils d'acceptation TEVV, SLO/RTO/RPO et `PINECONE_MIN_SCORE`.
- Plans Avatawork autorisant AX Brain et budgets/quotas par workspace.
- Autorité/procédure du retrait entreprise et durée de conservation de l'audit local.
- Acceptation DPO/RSSI de la résidence, des sous-traitants et de l'effacement fournisseur.

## Fichiers modifiés

- réconciliation : `ManagedRagReconciliationService`, listener cron et état d'opération ;
- cycle de vie : port `deleteAssistant`, adaptateur/fake Pinecone, `RagDataLifecycleService`, événement/listener pré-suppression workspace ;
- sécurité/tests : adapter, credentials, retrieval/logs, ingestion, lifecycle, migrations et fixture TEVV ;
- exploitation : `docs/pinecone-rag/{DEVELOPER-GUIDE,ADMIN-GUIDE,INCIDENT-RUNBOOK,KEY-ROTATION,DISCONNECTION-AND-DELETION,EXIT-AND-REINDEX,TEVV-BASELINE}.md` ;
- `docs/openapi.json`, `docs/README.md`, registre de preuves et script `evaluate-rag-reference.php` ;
- `composer.lock` et dépendances transitoires corrigées ; assets d'icônes régénérés.

## Migrations ajoutées

- Aucune en Gate 6 ; `Version45400` reste la migration RAG courante et équivalente MySQL/SQLite.

## Tests exécutés et résultats

- PHPUnit complet : 2 082 tests, 45 843 assertions, 2 skips, OK.
- PHPUnit RAG : 37 tests, 190 assertions, OK, y compris rejet d'un downgrade de région explicite.
- Vitest : 42 fichiers, 360 tests, OK.
- PHPCS ciblé : 94 fichiers, OK.
- PHPStan ciblé : OK.
- PHPMD RAG/plugin : exécuté, 65 alertes de maintenabilité et 0 erreur ; dette HOLD pilote.
- SQLite fraîche jusqu'à `Version45400` : OK, fichier 2 850 816 octets.
- MySQL réel : HOLD, `SQLSTATE[2002]`, serveur local indisponible.
- Cache : 592 routes, 112 mappings Doctrine, 288 templates Twig, OK.
- OpenAPI JSON et Composer validate : OK.
- Composer audit : 0 avis après passage de `league/commonmark` 2.8.2 à 2.10.0.
- Build Vite : OK ; quatre avertissements CSS et un avertissement de chunk préexistants.
- Contrôle ciblé après QA visuelle : 39 tests, 206 assertions, PHPCS et cache Twig, OK.
- MySQL local : `Version45400`, 111/111 migrations, aucune migration nouvelle ; aucune nouvelle erreur applicative après migration.
- Parcours authentifié : cockpit administrateur, statut workspace, abstention AX Brain et protection de la route non authentifiée vérifiés contre le backend local.

## Mesures TEVV synthétiques

- rappel passage 1,0000 ; top-1 0,7500 ; MRR 0,8750 ;
- citations 1,0000 ; affirmations supportées 1,0000 ; abstention 1,0000 ;
- injection contenue 1,0000 ; fuite inter-workspace 0 ; fraîcheur maximale simulée 35 s ;
- latence simulée moyenne/p95 44,83/71 ms ; coût import/question HOLD.

Ces mesures proviennent du fake et ne constituent aucune preuve Pinecone réelle.

## Risques résiduels

- La réponse 200 de suppression Assistant signifie « demande acceptée », pas preuve d'effacement de sauvegarde.
- La résidence EU des fichiers n'est pas établie malgré la région `eu` de l'Assistant.
- Latence, coût, quotas, rappel réel et comportement de suppression restent inconnus sans compte/corpus.
- Le retrait entreprise est techniquement borné au tenant Avatawork, mais son workflow humain/DPO reste HOLD.
- La dette PHPMD (complexité/couplage) augmente le coût de maintenance de l'adaptateur.
- Les deux tests complets ignorés sont préexistants ; ils ne concernent pas le module RAG.

## Prochaine action

L'utilisateur réalise les HOLD listés, puis l'équipe exécute le protocole pilote sur corpus non sensible, MySQL réel et Assistant EU. Aucune activation n'est automatique.

Décision : **GO pour revue et intégration locale sur la branche. HOLD pilote et production. Aucun GO fournisseur sur la seule base du fake.**
