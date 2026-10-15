# Sécurisation finale — état au 1er septembre 2026

## Gates

- **Confinement : PASS local.** Les Dossiers filtrent `sharepoint_import` au
  dépôt, au service de récupération et à l'assemblage du contexte. Le nettoyage
  idempotent ne trouve plus aucun artefact local.
- **Traitement : PASS local.** Le planificateur central est installé chaque
  minute, la synchronisation est paginée, reprenable et idempotente, et les
  états dépendent du nombre réel de documents prêts.
- **Citations : PASS automatisé.** Les marqueurs, cartes et URL sont vérifiés
  avant affichage et persistance ; toute incohérence produit une abstention.
- **Pinecone réel : HOLD.** Les secrets et le contrat API attendus ne sont pas
  présents ; le smoke test s'arrête avant tout appel distant.
- **ACL réelle A/B : HOLD.** Deux identités Microsoft aux droits SharePoint
  réellement différents restent nécessaires.

## Vérifications locales

- PHPUnit complet : 2 153 tests, 45 239 assertions, 2 tests ignorés.
- Vitest : 360 tests réussis.
- PHPUnit RAG : 57 tests, 294 assertions.
- PHPUnit Microsoft : 118 tests, 433 assertions.
- Installation SQLite fraîche : réussie jusqu'à `Version45900`.
- Migration MySQL locale : appliquée jusqu'à `Version45900`.
- PHPStan des modules modifiés : aucune erreur.
- Build Vite : réussi ; avertissements CSS et taille de bundle non bloquants.

Décision : **GO pour terminer la configuration fournisseur et exécuter le
pilote ; HOLD pour toute activation générale.**
