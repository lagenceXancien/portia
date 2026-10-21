# Temporal — moteur de workflows (Veille, missions des Agents, imports SharePoint)

Vérifié le 19/10/2026. Logiciel open source édité par Temporal Technologies Inc. (États-Unis), sous licence MIT. Pas de contrat avec l'éditeur : Portia l'utilise **auto-hébergé**. Droit applicable : sans objet (licence MIT).

## Ce que Portia lui envoie
Rien à l'éditeur. Sur le VPS de recette, `scripts/provision-vps.sh` installe le CLI Temporal et lance un serveur unique sur 127.0.0.1:7233 avec une base SQLite locale (`/var/lib/temporal/avatawork.db`). Les données des workflows (états des missions, de la Veille, des imports) restent sur notre serveur. Le SDK PHP (`temporal/sdk` 2.17.1) et les workers RoadRunner tournent aussi chez nous.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | Sans objet (auto-hébergé) ; licence du serveur : https://github.com/temporalio/temporal/blob/main/LICENSE | docs/2026-10-19_licence-serveur-temporal.txt |
| Politique d'usage acceptable / interdits | Sans objet | — |
| Politique de confidentialité | Sans objet | — |
| Accord de traitement des données (DPA / avenant RGPD) | Sans objet (aucun traitement par l'éditeur) | — |
| Liste des sous-traitants ultérieurs | Sans objet ; pour Temporal Cloud : trust center | — |
| Trust center / page sécurité | Temporal Cloud : https://trust.temporal.io (SOC 2 Type II, HIPAA ; sous-traitants Auth0, WorkOS, AWS, Google Cloud, Azure, IBM/DataStax, Elastic) | docs/2026-10-19_trust-center-temporal-cloud.html |
| Certifications et rapports | Temporal Cloud uniquement, via « Get access » sur le trust center | — |
| Conditions propres à l'IA / aux modèles, licences | CLI : https://github.com/temporalio/cli/blob/main/LICENSE ; SDK PHP : https://github.com/temporalio/sdk-php/blob/master/LICENSE.md (MIT tous les trois) | docs/2026-10-19_licence-cli-temporal.txt, docs/2026-10-19_licence-sdk-php.txt |
| Engagement de service (SLA) / page de statut | Aucun (auto-hébergé) | — |
| Contact DPO / sécurité / signalement d'abus | Sans objet | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non : rien n'est envoyé à l'éditeur. | Installation auto-hébergée |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? | Durée de rétention de l'historique fixée par nous (namespace) ; données dans la base SQLite du VPS. | provision-vps.sh |
| Où sont traitées et stockées les données ? | Sur le VPS de recette. | provision-vps.sh |
| Transferts hors UE | Aucun du fait de Temporal (dépend de l'emplacement du VPS). | — |
| Certifications | Sans objet en auto-hébergé. | — |
| Chiffrement en transit / au repos | Écoute sur 127.0.0.1 seulement ; pas de TLS ni de chiffrement de la base configurés (non nécessaires en local, à revoir si le serveur est exposé). | provision-vps.sh |
| Délai de notification d'une violation de données | Sans objet. | — |
| À qui appartiennent les résultats ? | À nous. | — |
| Garantie / indemnisation | Aucune : logiciel fourni « as is » (MIT). | LICENSE |
| Limitation de responsabilité | Exclusion totale de responsabilité de l'éditeur (MIT). | LICENSE |
| Droit d'intégrer et de revendre ? | Oui ; seule obligation : conserver la mention de copyright et la licence si on redistribue le logiciel. | LICENSE |
| Âge minimum, contenus interdits | Sans objet. | — |
| Marquage des contenus générés | Sans objet. | — |
| AI Act | Sans objet. | — |
| Spécifique | `.env.example` évoque un usage de Temporal Cloud en préproduction ; ce n'est pas le cas sur le VPS actuel. Si on y passe, il faudra un contrat et un DPA avec Temporal. | .env.example |

## Points d'attention pour Portia
- Le VPS lance `temporal server start-dev`, que la documentation dit **non prévu pour la production** (https://docs.temporal.io/cli/server). Avant la mise en production : serveur Temporal de production (base MySQL/PostgreSQL), sauvegardes de la base, ou Temporal Cloud avec contrat.
- La base SQLite contient les états des workflows (dont des données de mission) : l'inclure dans la sauvegarde chiffrée et dans le registre des traitements.
- Aucune obligation de licence en usage SaaS ; garder les mentions MIT si on livre un jour le logiciel à un client.

## Fichiers du dossier
- docs/2026-10-19_licence-serveur-temporal.txt — licence MIT du serveur
- docs/2026-10-19_licence-cli-temporal.txt — licence MIT du CLI (binaire installé sur le VPS)
- docs/2026-10-19_licence-sdk-php.txt — licence MIT du SDK PHP
- docs/2026-10-19_trust-center-temporal-cloud.html — trust center de Temporal Cloud (pour mémoire)
