# Gate 3 — État d’implémentation

Décision : **HOLD pour preuves SharePoint externes ; critères techniques locaux satisfaits pour poursuivre Gate 4**.

## Tickets terminés localement

- G3-A01 à A07 : sites, drives et bindings explicitement workspace-scoped, états/version/roles observés, repositories sécurisés, audits et cascades.
- G3-B01 à B07 : resolver contextualisé, URL/site ID, host allowlist, double grant `write/read`, service idempotent, révocation sans suppression distante et exact tenant.
- G3-C01 à C06 : drives normalisés et paginés, sélection contrôlée, racine dossier, stable IDs et états stale/revoked.
- G3-D01 à D07 : navigateur délégué, DTO minimal, continuation opaque bornée, erreurs Graph bornées et redaction.
- G3-E01 à E04 : lecteur Service distinct et strictement sans mutation, contexte et partitions mode/application.
- G3-F01 à F06 : binding WorkFolder avec contrôle `WORK_FOLDER_EDIT` avant Graph, dossier obligatoire, un binding par WorkFolder et absence d’adapter Flysystem.
- G3-G01 à G05 : ouverture après ACL Avatawork + Graph, URL `sharepoint.com` stricte, aucune download URL/token et audit pseudonymisé.
- G3-H01 à H05 : routes/OpenAPI, explorer avec breadcrumbs, sélection de drive, binding/unbinding confirmé, lifecycle site/binding et feature gate hérité de la Gate 2.
- G3-I01 à I09 : migrations jumelles et tests isolation/lifecycle/SSRF ; transports Graph fakes réservés aux tests.

## Compléments livrés avant Gate 5

- L’écran workspace Microsoft permet la connexion de site, la liste/sélection de bibliothèque, le binding WorkFolder, la navigation, la revalidation, la suspension, la déconnexion et l’unbinding.
- Les suspensions/déconnexions annulent les imports et écritures actifs au prochain point de contrôle local.

## HOLD externes

- Navigation réelle d’un utilisateur avec et sans ACL SharePoint.
- Double grant réel et retrait de chaque grant.
- Drive/dossier déplacé ou supprimé sur SharePoint et lien réel revalidé.
- Exercice tenant A/tenant B et workspace A/workspace B sur environnement Microsoft autorisé.
- Migration MySQL réelle faute de serveur local accessible.

## Preuves locales exécutées

- Tests Microsoft : 48 tests, 216 assertions, succès.
- Installation SQLite fraîche incluant `Version45100` : succès.
- PHPStan ciblé `src/Microsoft` : succès sans erreur.
- PHPCS ciblé des composants Gate 3 : succès après formatage ; les contrôles finaux sont répétés dans la régression cross-gate.

## Décision de sortie

**HOLD externe Gate 3, GO technique local borné vers Gate 4.** Les routes et l’UX lifecycle nécessaires à Gate 5 sont désormais terminées ; les preuves Microsoft réelles restent HOLD.
