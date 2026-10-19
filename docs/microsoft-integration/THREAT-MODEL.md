# Threat model — Microsoft Entra, Graph et SharePoint

| Menace | Frontière | Contrôle local | Preuve restante |
|---|---|---|---|
| Confusion tenant/workspace | OIDC, routes, jobs | `tid + oid`, issuer/audience exacts, repositories workspace-scoped, 404 borné | E2E sur deux tenants externes |
| Replay/substitution OAuth | Callback | state/nonce/PKCE/browser binding, transaction à usage unique | Test Conditional Access réel |
| Permission excessive | Graph | trois applications distinctes, scopes exacts, Service read-only local | Inspection consent/grants tenant |
| SSRF/redirection | Graph/download/upload | hôtes HTTPS Microsoft suffixés strictement, aucun userinfo/port/IP, chemins Graph construits par IDs | Capture de redirections réelles |
| Fuite de jeton/URL upload | navigateur/logs | coffre d’enveloppe, leases non sérialisables, réponses/audits bornés | Inspection APM/staging |
| Accès inter-workspace RAG | ingestion/retrieval | ownership non nul, ACL WorkFolder avant Graph et retrieval, chunks workspace-scoped | E2E multi-tenant |
| Injection indirecte | documents | enveloppe `EXTERNAL_UNTRUSTED_CONTENT`, metadata non fiable, instruction système de restitution | Red-team indépendant |
| Écriture ambiguë | réseau Graph | pas de retry POST aveugle, idempotence locale, `UNKNOWN_OUTCOME`, conflits `fail` | Chaos test tenant réel |
| Révocation tardive | sessions/jobs/chunks | versions authz et gate de capacité à chaque checkpoint | Exercice à l’échelle |
| Credential/clé compromis | coffre | XChaCha20-Poly1305, DEK enveloppée, clé versionnée hors DB, destruction logique | Rotation coffre/certificat réelle |
