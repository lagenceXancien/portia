# Gate 0 — État

Niveau de décision : Investment-grade
Statut : GO vers Gate 1 — implémentation locale uniquement
Confiance : Élevée — inspection du dépôt, du worktree et des sources Pinecone officielles
Couverture des preuves : Non mesurée
Inconnues bloquantes : résidence Assistant/fichiers ; SLO/RTO/RPO ; volumes ; rétention ; corpus TEVV
Décisions humaines requises : DPO/RSSI, Produit, Architecture/SRE et relecteur indépendant avant pilote
Validité des sources au : 2026-08-23

## Tickets terminés

- P0-AUD-01, P0-AUD-02 : DDD, Microsoft, SharePoint, RAG, Assistant, Plugin et fournisseurs cartographiés.
- P0-EVD-01 : API `2026-04`, Context API, opérations, limites et région vérifiées.
- P0-ADR-01, P0-EXIT-01 : ADR et stratégie de sortie ajoutées.
- P0-PORT-01 : ports fournisseur sans SDK Pinecone ajoutés.

## En cours

- Aucun ticket Gate 0.

## HOLD

- résidence réelle des blobs Assistant en EU ; décisions DPO/RSSI ; valeurs SLO ; corpus/golden set ; MySQL réel si indisponible.

## Fichiers modifiés

- `docs/pinecone-rag/*`
- `src/Rag/Application/Contracts/*`

## Migrations

- Aucune à Gate 0.

## Tests

- Syntaxe PHP `src/Rag` : 8/8 OK.
- PHPCS `src/Rag/Application/Contracts` : OK.
- PHPStan `src/Rag/Application/Contracts` : OK après correction du type d'entrée de `documentRefs`.
- Installation SQLite fraîche : OK (`scripts/verify-fresh-sqlite.php`).
- Migration MySQL : N/A, aucune migration ajoutée à cette Gate ; validation réelle reste HOLD si l'instance est indisponible.
- Build Vite : OK ; avertissements CSS/chunks préexistants, non bloquants pour cette Gate.

## Risques résiduels

- conflit documentaire `region=eu` / blob `us-central1` ; dépendance à un hôte data retourné ; métadonnées immuables sans remplacement ; API datée à surveiller.

## Prochaine action

Implémenter les agrégats workspace-scoped, repositories et migrations jumelles.

Décision : **GO vers Gate 1** pour l'implémentation locale avec fake. **HOLD pilote et production**.
