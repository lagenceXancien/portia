# Traçabilité Pinecone RAG

La progression technique locale ne vaut jamais autorisation de pilote ou de production.

| Gate | Tickets | Statut initial |
| --- | --- | --- |
| 0 | P0-AUD-01 cartographie DDD ; P0-AUD-02 audit Microsoft/RAG ; P0-EVD-01 preuves Pinecone ; P0-ADR-01 ADR ; P0-PORT-01 ports fournisseur ; P0-EXIT-01 sortie fournisseur | terminé — GO local / HOLD pilote |
| 1 | P1-DOM-01 connexion workspace ; P1-DOM-02 binding Assistant ; P1-DOM-03 document distant ; P1-DOM-04 opération ; P1-DOM-05 usage ; P1-DB-01 MySQL ; P1-DB-02 SQLite ; P1-SEC-01 secret serveur | terminé — GO local / HOLD pilote |
| 2 | P2-HTTP-01 transport ; P2-ASSIST-01 resolve/create ; P2-FILE-01 upsert/delete ; P2-OPS-01 polling/reconcile ; P2-CTX-01 Context API ; P2-RES-01 retry/jitter/Retry-After ; P2-CB-01 circuit ; P2-FAKE-01 fake strict | terminé — GO local / HOLD pilote |
| 3 | P3-SP-01 branchement pipeline ; P3-DEDUP-01 item/eTag/hash ; P3-META-01 métadonnées ; P3-LIFE-01 move/delete/retrait ; P3-CONV-01 formats | terminé — GO local / HOLD pilote |
| 4 | P4-AUTH-01 scope ACL ; P4-FILTER-01 filtre obligatoire ; P4-VERIFY-01 revalidation ; P4-CITE-01 citations locales ; P4-PLUGIN-01 AX Brain ; P4-ABSTAIN-01 abstention | terminé — GO local / HOLD pilote |
| 5 | P5-ADMIN-01 readiness ; P5-WS-01 activation/import/statut ; P5-USER-01 AX Brain/sources ; P5-HTTP-01 handlers minces ; P5-DIAG-01 diagnostics sûrs | terminé — GO local / HOLD pilote |
| 6 | P6-TEST-01 isolation/révocation ; P6-TEST-02 résilience ; P6-TEST-03 cycle de vie ; P6-TEST-04 injection/logs ; P6-TEVV-01 golden set ; P6-DOC-01 OpenAPI/guides/runbooks ; P6-EXIT-01 exercice sortie | terminé localement — GO revue / HOLD pilote-production |

## HOLD utilisateur

- H-ACCOUNT : compte/plan Standard.
- H-KEY : clé API dédiée déposée hors conversation dans le secret indiqué.
- H-RESIDENCY : région et résidence confirmées contractuellement.
- H-CORPUS : corpus non sensible.
- H-GOLDEN : questions/réponses de référence.
- H-DPO : accord DPO/RSSI avant document client sensible.
- H-MYSQL : instance MySQL de validation si indisponible localement.
