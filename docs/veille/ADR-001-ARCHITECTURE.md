# ADR-001 - Architecture du module de veille

- Statut : accepte
- Date : 2026-07-22

## Decision

La veille devient un module coeur `Watch`, distinct du module `Ai`. Le module
`Watch` possede le cycle de vie des veilles, executions, documents, signaux,
alertes et digests. `Ai` reste un fournisseur de capacites (collecte web,
embeddings et modeles) et porte la facade de compatibilite `WebMonitor` pendant
la migration.

L'interface utilisateur est une application Avatawork native accessible sous
`/app/veille`, avec une vue contextualisee dans chaque Work Folder. Les droits
sont toujours derives du Work Folder ; aucune ACL parallele n'est creee.

## Orchestration

Temporal est la cible durable. Le SDK PHP officiel `temporal/sdk` 2.17 est
execute par RoadRunner 2025.1 avec une task queue versionnee
`avatawork-watch-v1`. Les workflows ne font ni HTTP, ni Doctrine, ni lecture de
l'horloge systeme. Ces effets sont isoles dans des activites idempotentes.

Le workflow de sonde `Avatawork.Watch.TemporalProbe` est conserve dans le
produit : il verifie timer, retry, serialisation et disponibilite du worker. Le
workflow metier `Avatawork.Watch.ExecuteV1` execute dix activites versionnees
sur la meme task queue. Son contrat d'exploitation est detaille dans
`ORCHESTRATION.md`.

En local et dans les tests unitaires, l'application peut utiliser un
orchestrateur synchrone respectant le meme port de lancement. Cette possibilite
n'est pas une cible de production : staging et production echouent fermees si
Temporal est selectionne mais mal configure.

## Stockage

Doctrine/MySQL reste la source de verite des metadonnees. SQLite couvre
l'installation fraiche et les tests. Le contenu brut est adresse par une cle
opaque via un port `EvidenceStorageInterface` : Flysystem local en
developpement, S3 compatible en staging. Les traces ne contiennent jamais le
contenu brut.

## Configuration et prerequis

| Element | Local/test | Staging |
|---|---|---|
| PHP | 8.2 avec `sockets` | 8.2 avec `sockets`, `grpc`, `protobuf` |
| Temporal | serveur dev ou orchestrateur local | Temporal Cloud |
| Worker | RoadRunner local | service systemd RoadRunner |
| Preuves | Flysystem prive local | bucket S3 prive |
| Traces | no-op/OTel local | OTel + Langfuse prive |

Les secrets Temporal/S3/Langfuse sont fournis par le gestionnaire de secrets de
l'infrastructure. Ils ne passent ni par Git ni par une reponse API.

## Consequences

- Les appels reseau quittent le cron synchrone et les requetes HTTP.
- L'etat fonctionnel d'une veille est distinct de sa sante technique.
- Les effets externes doivent porter une cle d'idempotence stable.
- Une nouvelle version de workflow est ajoutee pour toute evolution non
  deterministe ; une execution existante ne change jamais de logique en place.
- Le deploiement doit faire tourner anciens et nouveaux workers pendant la
  fenetre de migration.

## Alternatives ecartees

- Etendre uniquement `WebMonitorEntity` : insuffisant pour les runs, preuves,
  signaux et livraisons.
- Executer la collecte dans cron : non compatible avec 10 000 veilles, les
  retries durables et une latence critique inferieure a cinq minutes.
- Construire une file proprietaire : cout d'exploitation et de fiabilite sans
  benefice produit.

## References de validation

- SDK PHP Temporal : https://github.com/temporalio/sdk-php
- Worker PHP RoadRunner : https://docs.roadrunner.dev/docs/workflow-engine/worker
- Healthchecks RoadRunner : https://docs.roadrunner.dev/docs/logging-and-observability/health
