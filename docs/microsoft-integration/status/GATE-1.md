# Gate 1 — État d’implémentation

Décision : **HOLD pour preuve Entra externe ; critères techniques locaux satisfaits pour poursuivre la Gate 2**.

## Tickets terminés localement

- G1-A01 à G1-A10 : compte géré sans e-mail fictif, `tid + oid`, memberships explicites, migrations et confidentialité.
- G1-B01, B02, B04, B06 : manifests séparés, rôles applicatifs et groupes directs par Object ID.
- G1-B05 : workload assertion ou certificat RS256 via trousseau versionné hors base.
- G1-C01 à C10 : discovery/JWKS bornés, validation stricte, PKCE, transaction one-shot et provider dédié.
- G1-D01 à D07 : machine d’état, commandes partagées, routes, UI opérateur et politique indépendante du canal.
- G1-E01 à E08 : résolution stable, fail-closed overage, synchronisation des rôles, ACL workspace/ressource et sélection explicite.
- G1-F01 à F08 : contexte de session versionné, TTL court, guard, révocation d’urgence, invalidation cache et runbook.
- G1-G01 à G05 : API/UI, erreurs bornées, audit pseudonymisé et métrique de résultat.
- G1-H01 à H10 : tests automatisés locaux, migrations parallèles et régression ciblée.

## HOLD externes

- G1-B03 : preuve réelle de `appRoleAssignmentRequired=true` et refus d’un utilisateur non assigné.
- G1-B04 : preuve tenant que seuls les groupes directement assignés sont émis.
- G1-B05 : exercice réel de rotation/révocation du credential dans un environnement Microsoft autorisé.
- G1-H04/H06/H07/H10 : scénarios bout-en-bout sur deux tenants et comptes réellement désactivés/révoqués.

Ces HOLD n’autorisent aucun pilote et ne sont pas transformés en preuve simulée. Le fake cryptographique reste limité aux tests.

## Preuves locales exécutées

- `php vendor/bin/phpunit tests/Unit/Microsoft tests/Unit/User/OAuthTransactionStoreTest.php` : 26 tests, 138 assertions, succès.
- `composer qa:sqlite` : création fraîche SQLite, migrations et schéma, succès.
- `php vendor/bin/phpstan analyse` ciblé sur le module Microsoft et ses nouveaux ports : succès sans erreur.
- `php vendor/bin/phpcs --warning-severity=0` ciblé sur le module Microsoft et ses tests : succès.
- `npm.cmd run build` : build Vite de production réussi ; avertissements CSS et taille de chunk préexistants conservés.
- Validation JSON d’OpenAPI et des manifests Entra : succès.
- PHPStan global : 252 erreurs historiques hors delta Microsoft ; cette dette interdit de présenter le contrôle global comme vert.
- Migration MySQL réelle : **HOLD** faute de serveur MySQL local accessible ; la migration jumelle et son test statique de parité sont présents, mais ne remplacent pas une exécution réelle.

## Décision de sortie

**HOLD externe Gate 1, GO technique local borné vers Gate 2.** Aucun pilote, déploiement ou consentement réel n’est autorisé par cette décision.
