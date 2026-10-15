# Registre de preuves Pinecone RAG

| evidence_id | claim | tag | source | checked_at | scope | confidence | material | expires_at | status |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| PC-API-001 | l'API Assistant courante documentée exige `X-Pinecone-Api-Version: 2026-04` | [FAIT EXTERNE] | https://docs.pinecone.io/reference/api/2026-04/assistant/create_assistant | 2026-08-23 | Assistant HTTP | élevée, source fournisseur | oui | changement/version API | vérifié |
| PC-API-002 | Assistant accepte `region=eu` | [FAIT EXTERNE] | https://docs.pinecone.io/reference/api/2026-04/assistant/create_assistant | 2026-08-23 | création Assistant | élevée, source fournisseur | oui | changement offre | vérifié |
| PC-DATA-001 | la page fichiers indique un blob GCS `us-central1` | [FAIT EXTERNE] | https://docs.pinecone.io/guides/assistant/files-overview | 2026-08-23 | fichiers Assistant | élevée, source fournisseur, portée contractuelle non établie | oui | clarification contractuelle | contesté/HOLD |
| PC-API-003 | upsert/suppression fichiers sont asynchrones et suivis par opération | [FAIT EXTERNE] | https://docs.pinecone.io/reference/api/2026-04/assistant/upsert_file | 2026-08-23 | fichiers `2026-04` | élevée | oui | changement API | vérifié |
| PC-API-004 | Context API retourne passages, références et usage, avec filtre | [FAIT EXTERNE] | https://docs.pinecone.io/reference/api/2026-04/assistant/context_assistant | 2026-08-23 | Context API | élevée | oui | changement API | vérifié |
| PC-API-005 | la suppression d'un Assistant utilise `DELETE /assistant/assistants/{assistant_name}` et une réponse 200 signifie demande acceptée | [FAIT EXTERNE] | https://docs.pinecone.io/reference/api/2026-04/assistant/delete_assistant | 2026-08-23 | cycle de vie Assistant | élevée | oui | changement API/rétention | vérifié |
| PC-SEC-001 | les réponses peuvent contenir une URL signée publiquement accessible | [FAIT EXTERNE] | https://docs.pinecone.io/guides/assistant/files-overview | 2026-08-23 | fichiers/contexte | élevée | oui | changement API | vérifié |
| PC-LIMIT-001 | Standard : fichier texte/DOCX/JSON/MD max 10 MB, PDF max 100 MB, métadonnées 16 KB | [FAIT EXTERNE] | https://docs.pinecone.io/reference/api/assistant/assistant-limits | 2026-08-23 | Standard | élevée | oui | changement plan/limite | vérifié |
| AVA-ARCH-001 | Avatawork suit DDD modulaire avec ports et contrôleurs minces | [DONNÉE INTERNE] | docs/developer/ARCHITECTURE.md | 2026-08-23 | dépôt courant | élevée, inspection dépôt | oui | changement architecture | vérifié |
| AVA-MS-001 | SharePoint est importé explicitement via Graph avec provenance et ACL Avatawork | [DONNÉE INTERNE] | src/Microsoft et docs/microsoft-integration/status/GATE-4.md | 2026-08-23 | branche courante | élevée, inspection code/tests | oui | changement pipeline | vérifié |
| AVA-DEC-001 | Pinecone Assistant Standard est retenu | [DÉCISION] | brief utilisateur | 2026-08-23 | pilote | élevée, autorité à formaliser | oui | changement décision | vérifié |

Owner des sources internes et poids de matérialité : À définir par l'autorité. Couverture des preuves : Non mesurée.
