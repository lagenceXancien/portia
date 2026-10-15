# Gate 2 — État d’implémentation

Décision : **HOLD pour preuves Microsoft externes ; fondation technique locale en validation**.

## Tickets terminés localement

- G2-A01 à A06 : value objects stricts, applications distinctes, credential délégué, grants Selected, versions et repositories workspace-scoped.
- G2-B01 à B08 : manifests Delegated/Service prod et hors-prod, permissions minimales, credentials certificat/workload, runbook octroi/retrait et validation fail-closed des client IDs.
- G2-C01 à C08 : TokenVault, chiffrement par enveloppe XChaCha20-Poly1305, AAD workspace/tenant/oid/app/version, keyring versionné, rotation, révocation et redaction.
- G2-D01 à D08 : transaction OAuth one-shot workspace/tenant, state/nonce/browser binding/PKCE, callback séparé, `tid + oid`, scopes, refresh rotatif, `REAUTH_REQUIRED` et déconnexion.
- G2-E01 à E05 : acquisition app-only exact-tenant, cache partitionné, validation stricte du rôle unique `Sites.Selected`, invalidation et health probe sans token.
- G2-F01 à F10 : client Graph contextualisé, allowlist, timeouts, pagination bornée, `Retry-After`, backoff+jitter, idempotence, circuit partitionné, erreurs bornées et checkpoints avant retry.
- G2-G01 à G05 : métadonnées/probe Selected, Service read-only avant token, état de vérification, endpoint rate-limité/audité et détection de permissions globales.
- G2-H01 à H08 : migrations jumelles, tests crypto/Graph/isolation, runbook et contrôles de fuite.

## HOLD externes

- Création réelle des deux inscriptions, consentements et inspection des permissions sur tenant autorisé.
- Octroi réel Delegated `write` et Service `read`, puis révocation unitaire/globale.
- Rotation réelle de certificat, workload identity ou credential fédéré.
- Preuve réelle que Service échoue en écriture et que Delegated respecte à la fois le grant et le droit utilisateur.
- Exercice incident/reconnexion avec refresh token expiré ou révoqué.

Ces preuves ne sont pas simulées. Les transports fakes restent exclusivement dans les tests.

## Preuves locales exécutées

- `php vendor/bin/phpunit tests/Unit/Microsoft tests/Unit/User/OAuthTransactionStoreTest.php` : 42 tests, 188 assertions, succès.
- Cas couverts : scopes globaux refusés, client IDs distincts, Service write refusé, pagination, nextLink SSRF, `Retry-After`, checkpoint avant retry, circuit tenant-isolé, `UNKNOWN_OUTCOME`, redaction, AAD, altération, substitution workspace, rotation et révocation.
- `composer qa:sqlite` : installation fraîche avec `Version45000`, tables et colonnes Gate 2 vérifiées, succès.
- `php vendor/bin/phpstan analyse src/Microsoft --no-progress` : succès sans erreur.
- PHPCS ciblé module, handlers, tests et migrations Gate 2 : succès.
- OpenAPI et six manifests Entra : JSON valide.
- Migration MySQL réelle : **HOLD**, aucun serveur MySQL local accessible ; la migration jumelle et le test de parité ne remplacent pas son exécution.

## Décision de sortie

**HOLD externe Gate 2, GO technique local borné vers Gate 3.** Le probe d’écriture déléguée reste explicitement non démontré avant Gate 5 et aucune activation pilote n’est permise.
