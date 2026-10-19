# Intégration Codex dans Avatawork — dossier de développement

Date : 8 septembre 2026. Base inspectée : `bb704ca20f91ca96edb3238c927806bf8943631a` (branche `main`).

**Cible choisie par le propriétaire produit : Avatawork prêt à l'emploi, moteur Codex App Server, authentification API financée par Avatawork, crédits et plafonds par entreprise.** Ce dossier décrit une réalisation complète jusqu'à l'exploitation. Il ne propose ni pilote commercial ni architecture jetable.

**Restriction découverte : la maturité production d'App Server n'est pas établie.** La documentation officielle comporte une restriction de support, et le CLI installé affiche également `[experimental]`. Le plan est livré, mais l'autorisation de mise en production reste HOLD. Les vérifications hors ligne ne prouvent pas le fonctionnement avec une clé API ou sur l'hébergement cible.

## Lecture

Orientation validée : [moteur commun et capacités configurables](adrs/002-shared-engine-capabilities.md). Brain, Flow et Revenue sont des capacités métier, sans agent distinct par défaut. Voir le [plan révisé](development-plan.md) et son application à la [doctrine Agence X](doctrine-agence-x-analysis.md).

Pour démarrer : [D00 — cadrage des vérifications techniques et fournisseur](d00-framing.md).

1. [Décision et périmètre](decision-memo.md)
2. [Capacités, sources et preuves](evidence-register.md)
3. [Architecture, données et frontières de confiance](architecture.md)
4. [Contrats Avatawork et mapping Codex](contracts.md)
5. [Lots de développement et critères de fin](development-plan.md)
6. [Crédits, plafonds et coût fournisseur](billing.md)
7. [Plan de qualification](validation-plan.md)
8. [Exploitation et sortie](operations.md)
9. [Inconnues à résoudre](assumptions.md), [risques](risk-register.md), [alternatives](alternatives.md)
10. [Décisions d'architecture proposées](adrs/001-integration-boundaries.md), [conditions de livraison](go-no-go.md)

## Ce qui a réellement été vérifié

- Lecture ciblée du code : suivi des générations, streaming, contexte et accès, réservations et régularisation des crédits, nettoyage cron, orchestration Temporal de veille, stockage privé, audit, modèles de documents.
- Consultation des pages officielles listées dans le registre.
- Exécution locale de `codex --version`, de l'aide App Server et des deux générateurs JSON Schema (avec et sans champs expérimentaux). Version observée : `0.153.4`.
- Comparaison des schémas : voir [preuve reproductible](evidence/offline-verification.json) et [script](evidence/verify-offline.ps1).

Aucune lecture de clé API, aucune génération payante, aucune connexion de plugin, aucune installation de runtime, aucune modification applicative, aucune action de production. Aucun test métier n'est présenté comme exécuté. Les noms de nouveaux services, tables, routes et états sont des spécifications proposées, pas des fonctionnalités existantes.

## Règle de lecture

`[FAIT EXTERNE]` = documentation officielle ; `[DONNÉE INTERNE]` = code ou observation locale ; `[CONTRAINTE]` = choix utilisateur ou frontière imposée ; `[HYPOTHÈSE]` = conception proposée, à qualifier ; `[ESTIMATION]` = calcul avec variables ; `[DÉCISION]` = choix effectivement validé par un décideur.

Une présence dans un schéma ne garantit ni disponibilité par compte, ni support production, ni stabilité. Les déclarations explicites de restriction priment sur la présence d'un nom de méthode.
