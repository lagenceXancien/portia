# Langfuse — observabilité de la Veille (optionnelle)

Vérifié le 19/10/2026. Entité contractante (Langfuse Cloud) : Langfuse GmbH (Allemagne) pour l'offre à l'usage, sinon l'entité ClickHouse indiquée au bon de commande (ClickHouse, Inc., États-Unis). Les conditions et le DPA de langfuse.com redirigent désormais vers ClickHouse, et la licence du code porte « Copyright (c) 2023-2026 ClickHouse, Inc. ». Droit applicable / tribunal : droit du Delaware, tribunaux du Delaware (conditions ClickHouse du 24/06/2026).

## Ce que Portia lui envoie
Rien par défaut : `WATCH_LANGFUSE_OTEL_ENDPOINT` est vide. Si on l'active, la Veille exporte des traces OTLP vers une instance Langfuse **privée ou auto-hébergée** (prévu ainsi dans `.env.example`). Le code n'exporte que des champs techniques sur liste blanche ; ni preuves brutes, ni prompts, ni e-mails, ni secrets. Les autres appels IA (chat, Agents) ne sont pas tracés dans Langfuse.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | https://langfuse.com/terms → https://clickhouse.com/legal/clickhouse-general-terms-and-conditions | docs/2026-10-19_conditions-clickhouse.html |
| Politique d'usage acceptable / interdits | Dans les conditions ClickHouse §1.3 | docs/2026-10-19_conditions-clickhouse.html |
| Politique de confidentialité | https://langfuse.com/privacy | docs/2026-10-19_confidentialite.html |
| Accord de traitement des données (DPA / avenant RGPD) | https://langfuse.com/security/dpa → https://clickhouse.com/legal/agreements/data-processing-addendum (10/04/2026, couvre Langfuse Cloud) | docs/2026-10-19_dpa-clickhouse.html |
| Liste des sous-traitants ultérieurs | https://clickhouse.com/legal/agreements/langfuse-subprocessors (10/08/2026) : AWS, AWS Bedrock (fonctions IA si utilisées), Salesforce, Pylon, Google Workspace, Waypoint, GitHub, kapa.ai + filiales ClickHouse | docs/2026-10-19_sous-traitants.html |
| Trust center / page sécurité | https://langfuse.com/security | docs/2026-10-19_page-securite.html |
| Certifications et rapports | SOC 2 Type II, ISO 27001 (audits annuels), HIPAA (région dédiée), pentest annuel ; rapports à demander : https://langfuse.com/request-security-docs | — |
| Conditions propres à l'IA / aux modèles, licences | Code open source sous licence MIT (« MIT Expat »), sauf dossiers `ee/` sous licence commerciale : https://github.com/langfuse/langfuse/blob/main/LICENSE | docs/2026-10-19_licence-LICENSE.txt |
| Engagement de service (SLA) / page de statut | https://status.langfuse.com | — |
| Contact DPO / sécurité / signalement d'abus | security@clickhouse.com ; privacy@clickhouse.com ; failles : https://langfuse.com/security/responsible-disclosure | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non prévu : la licence accordée se limite à fournir le service, au support et aux obligations légales. Pas d'engagement explicite trouvé. | Conditions ClickHouse §4.2 |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Durée réglable par le client ; suppression et masquage disponibles. En auto-hébergé : c'est nous qui décidons. | https://langfuse.com/security |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Cloud : UE = AWS eu-west-1 (Irlande), US = us-west-2, Japon. Auto-hébergé : sur notre serveur, possible hors ligne. | Page sécurité ; DPA §6.1 |
| Transferts hors UE : SCC, DPF ? | SCC + avenant UK + adaptation suisse ; DPF seulement « dans la mesure où » ClickHouse est certifié. | DPA §6 |
| Certifications | SOC 2 Type II, ISO 27001, HIPAA. ISO 42001 : non trouvé. | Page sécurité |
| Chiffrement en transit / au repos | Oui pour Postgres, ClickHouse, Redis, S3. | Page sécurité |
| Délai de notification d'une violation de données | « Promptement », sans délai chiffré. | DPA §7 |
| À qui appartiennent les résultats générés ? | Sans objet (outil de traces) ; données client au client. | Conditions |
| Garantie / indemnisation droits d'auteur | Indemnisations prévues aux conditions ClickHouse (détail non extrait). | Conditions |
| Limitation de responsabilité | 12 mois de sommes payées ; plafond renforcé pour incidents de données (max(100 000 $, 2× 12 mois)) ; 10 000 $ en essai. | Conditions §9 |
| Droit d'intégrer et de revendre ? | Cloud : revente et accès de tiers interdits. Auto-hébergé MIT : libre, avec mention de la licence. | Conditions §1.3.2 ; LICENSE |
| Âge minimum, contenus interdits, usages à haut risque | Non pertinent pour cet usage. | — |
| Marquage des contenus générés | Sans objet. | — |
| AI Act | Sans objet (outil d'observabilité). | — |
| Spécifique | Les traces contiennent normalement prompts et réponses : c'est la raison de la liste blanche côté Portia. | Code Portia (`OtlpHttpWatchTelemetry`) |

## Points d'attention pour Portia
- Garder l'option **auto-hébergée** (MIT) prévue par la configuration : aucun transfert à un tiers. Ne pas utiliser les dossiers `ee/` sans licence commerciale.
- Si on passe un jour au Cloud : choisir la région UE, signer le DPA ClickHouse, et noter que l'entité a changé (ClickHouse).
- Ne pas élargir la liste blanche des champs exportés sans revue (prompts et e-mails exclus aujourd'hui).

## Fichiers du dossier
- docs/2026-10-19_page-securite.html — page sécurité et conformité
- docs/2026-10-19_conditions-clickhouse.html — conditions générales ClickHouse (24/06/2026)
- docs/2026-10-19_dpa-clickhouse.html — DPA ClickHouse couvrant Langfuse Cloud (10/04/2026)
- docs/2026-10-19_sous-traitants.html — sous-traitants Langfuse Cloud (10/08/2026)
- docs/2026-10-19_confidentialite.html — politique de confidentialité
- docs/2026-10-19_licence-LICENSE.txt — licence du dépôt (MIT + dossiers ee/)
