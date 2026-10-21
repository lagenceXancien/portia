# Scaleway — stockage des sauvegardes chiffrées nocturnes (Object Storage)

Vérifié le 19/10/2026. Entité contractante : **Scaleway SAS**, 8 rue de la Ville l'Évêque, 75008 Paris (RCS Paris 433 115 904), France. Droit applicable / tribunal : **droit français ; tribunal de commerce de Paris** (conditions générales) ; DPA : droit français, juridictions du ressort de la cour d'appel de Paris.

## Ce que Portia lui envoie
Chaque nuit, `scripts/backup-vps.sh` envoie le dump de la base, les fichiers téléversés, les fichiers privés, les clés et le `.env` vers un bucket Object Storage, région **fr-par** (Paris) par défaut. Tout est **chiffré côté serveur Portia avant l'envoi** (rclone crypt) : Scaleway ne stocke que des fichiers illisibles. Rétention : 30 jours pour les fichiers remplacés et les dumps.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | [Page contrats](https://www.scaleway.com/en/contracts/) ; [CGS 2026 (FR)](https://www-uploads.scaleway.com/Conditions_Generales_de_Services_v2026_a0028de41c.pdf) ; [General Terms (EN, 17/07/2024)](https://www-uploads.scaleway.com/General_Terms_of_Services_v17072024_45d4879c08.pdf) ; [Conditions spécifiques Storage](https://www-uploads.scaleway.com/Specific_Conditions_Storage_4abcda87c7.pdf) ; [Conditions spécifiques fusionnées 2026](https://www-uploads.scaleway.com/2026_EN_MERGED_SPECIFIC_CONDITIONS_7070ad2ec4.pdf) | `docs/2026-10-19_conditions-generales-fr-2026.pdf`, `docs/2026-10-19_general-terms-en-2024.pdf`, `docs/2026-10-19_conditions-specifiques-stockage.pdf`, `docs/2026-10-19_conditions-specifiques-en-2026.pdf`, `docs/2026-10-19_contrats.html` |
| Politique d'usage acceptable / interdits | Intégrée aux conditions générales (pas de document AUP séparé trouvé sur la page contrats) | voir PDF ci-dessus |
| Politique de confidentialité | [Privacy policy](https://www.scaleway.com/en/privacy-policy/) | `docs/2026-10-19_confidentialite.html` |
| Accord de traitement des données (DPA / avenant RGPD) | [DPA du 1er juin 2024](https://www-uploads.scaleway.com/DPA_2024_ENG_b0abb5cc26.pdf) ; [SCC responsable → sous-traitant](https://www-uploads.scaleway.com/CCT_Controller_to_Processor_0b5e47bb5c.pdf) | `docs/2026-10-19_dpa-2024.pdf`, `docs/2026-10-19_clauses-types-responsable-sous-traitant.pdf` |
| Liste des sous-traitants ultérieurs | [Subprocessor list](https://www.scaleway.com/en/subprocessorlist/) (dernière revue indiquée : juillet 2025) ; [historique](https://www.scaleway.com/en/subprocessorlist/history/) | `docs/2026-10-19_sous-traitants.html` |
| Trust center / page sécurité | [Security and compliance](https://www.scaleway.com/en/security-and-compliance/) ; [Mesures techniques et organisationnelles (TOM)](https://www-uploads.scaleway.com/Technical_and_Organizational_Measures_v17072024_a74508104e.pdf) | `docs/2026-10-19_securite.html`, `docs/2026-10-19_mesures-techniques-organisationnelles.pdf` |
| Certifications et rapports | ISO/IEC 27001:2022 ; HDS (depuis juillet 2024, Object Storage inclus, centres de données français) ; SecNumCloud **en cours**, non obtenu — [HDS](https://www.scaleway.com/en/security-and-compliance/hds/), [SecNumCloud](https://www.scaleway.com/en/security-and-compliance/secnumcloud/) | `docs/2026-10-19_hds.html`, `docs/2026-10-19_secnumcloud.html` |
| Conditions propres à l'IA / aux modèles, licences | Sans objet (Object Storage). Pour mémoire : [conditions spécifiques AI Services](https://www-uploads.scaleway.com/Specific_Conditions_AI_Services_275907180f.pdf) | lien seul |
| Engagement de service (SLA) / page de statut | [SLA Object Storage](https://www.scaleway.com/en/object-storage/sla/) : 99,9 % (classe Standard Multi-AZ), 99 % (One Zone, Glacier) ; avoirs 10 / 25 / 50 % ; durabilité annoncée 99,999999999 % ; [status.scaleway.com](https://status.scaleway.com/) | `docs/2026-10-19_sla-object-storage.html`, `docs/2026-10-19_object-storage.html` |
| Contact DPO / sécurité / signalement d'abus | Coordonnées du DPO dans la [politique de confidentialité](https://www.scaleway.com/en/privacy-policy/) ; accord de pentest client : [PDF](https://www-uploads.scaleway.com/SCW_EXT_007_Accord_Pentest_Clients_Scaleway_EN_v_1_2_62d4ec1eab.pdf) | lien seul |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non applicable : stockage simple, Scaleway agit en sous-traitant. De plus les sauvegardes sont chiffrées par Portia, Scaleway ne peut pas les lire. | [DPA](https://www-uploads.scaleway.com/DPA_2024_ENG_b0abb5cc26.pdf) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Ce que Portia y dépose, tant que Portia le garde (rétention de 30 jours réglée par notre script). En fin de contrat, restitution ou suppression selon l'article 6.3.3 du DPA. | [DPA art. 6](https://www-uploads.scaleway.com/DPA_2024_ENG_b0abb5cc26.pdf), `scripts/backup-vps.sh` |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Région choisie par bucket ; Portia utilise **fr-par (Paris)**. Régions Object Storage toutes dans l'UE : Paris, Amsterdam, Varsovie, Milan. Infrastructure « 100 % européenne », hors Cloud Act selon Scaleway. | [Object Storage](https://www.scaleway.com/en/object-storage/), [Security](https://www.scaleway.com/en/security-and-compliance/) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | Pas de transfert pour le stockage en région fr-par. SCC publiées pour les cas de transfert ; certains sous-traitants « support / paiement / marketing » de la politique de confidentialité peuvent être hors UE (concerne les données de compte, pas le contenu). | [SCC](https://www-uploads.scaleway.com/CCT_Controller_to_Processor_0b5e47bb5c.pdf), [Privacy policy](https://www.scaleway.com/en/privacy-policy/) |
| Certifications | ISO/IEC 27001:2022 ; HDS (Object Storage compris, France) ; SecNumCloud en cours (non obtenu au 19/10/2026). Pas de SOC 2 trouvé. | [Security](https://www.scaleway.com/en/security-and-compliance/), [HDS](https://www.scaleway.com/en/security-and-compliance/hds/) |
| Chiffrement en transit / au repos | HTTPS vers `s3.fr-par.scw.cloud` ; mesures détaillées dans les TOM. Côté Portia : chiffrement client (rclone crypt) avant envoi, clé jamais confiée à Scaleway. | [TOM](https://www-uploads.scaleway.com/Technical_and_Organizational_Measures_v17072024_a74508104e.pdf) |
| Délai de notification d'une violation de données | « Dès que possible » après en avoir eu connaissance (pas de délai chiffré). | [DPA art. 9.1.1](https://www-uploads.scaleway.com/DPA_2024_ENG_b0abb5cc26.pdf) |
| À qui appartiennent les résultats générés ? | Sans objet. Le contenu reste au client. | [Conditions générales](https://www-uploads.scaleway.com/General_Terms_of_Services_v17072024_45d4879c08.pdf) |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Aucune (le client répond de son contenu). | idem |
| Limitation de responsabilité | Plafond annuel cumulé = montants payés par le client sur les **6 mois** précédant le fait dommageable. | [General Terms, art. 15](https://www-uploads.scaleway.com/General_Terms_of_Services_v17072024_45d4879c08.pdf) |
| A-t-on le droit d'intégrer le service et de le revendre ? Répercuter ses règles ? | Usage interne (sauvegarde) : pas de revente, question sans objet. | — |
| Âge minimum, contenus interdits, usages à haut risque | Contenus illicites interdits par les conditions générales. | idem |
| Marquage des contenus générés | Sans objet. | — |
| AI Act | Sans objet. | — |
| Spécifique | Seule la classe **Standard Multi-AZ** garantit la durabilité en cas de perte d'un centre de données ; One Zone non. | [Conditions spécifiques Storage](https://www-uploads.scaleway.com/Specific_Conditions_Storage_4abcda87c7.pdf) |

## Points d'attention pour Portia
- Le chiffrement côté Portia est la vraie garantie : **conserver le mot de passe et le sel rclone (`BACKUP_CRYPT_PASSWORD`, `BACKUP_CRYPT_SALT`) hors du serveur** (coffre de l'agence). Sans eux, les sauvegardes sont perdues ; si le serveur Hostinger est perdu avec eux, impossible de restaurer.
- Vérifier dans la console que le bucket est en **Standard Multi-AZ** (pas One Zone) et en région fr-par.
- S'abonner aux notifications de changement de sous-traitants (le préavis de 30 jours ne joue que si on y est abonné, DPA art. 7.4).
- Responsabilité limitée à 6 mois de factures : montant très faible pour un petit bucket ; la valeur est dans la souveraineté (France, hors Cloud Act) et l'ISO 27001.
- Les clés d'API Scaleway (`SCW_ACCESS_KEY` / `SCW_SECRET_KEY`) doivent être limitées à Object Storage sur ce seul projet.

## Fichiers du dossier
- `docs/2026-10-19_contrats.html` — page de tous les contrats Scaleway.
- `docs/2026-10-19_conditions-generales-fr-2026.pdf` — Conditions générales de services 2026 (FR).
- `docs/2026-10-19_general-terms-en-2024.pdf` — General Terms of Services (EN, 17/07/2024 ; droit français, plafond).
- `docs/2026-10-19_conditions-specifiques-en-2026.pdf` — conditions spécifiques fusionnées 2026.
- `docs/2026-10-19_conditions-specifiques-stockage.pdf` — conditions spécifiques Storage (classes, durabilité).
- `docs/2026-10-19_dpa-2024.pdf` — DPA du 1er juin 2024.
- `docs/2026-10-19_clauses-types-responsable-sous-traitant.pdf` — SCC responsable → sous-traitant.
- `docs/2026-10-19_mesures-techniques-organisationnelles.pdf` — mesures techniques et organisationnelles.
- `docs/2026-10-19_sous-traitants.html` — liste des sous-traitants ultérieurs.
- `docs/2026-10-19_securite.html` — page sécurité et conformité (ISO 27001, HDS, SecNumCloud).
- `docs/2026-10-19_hds.html`, `docs/2026-10-19_secnumcloud.html` — détails HDS et SecNumCloud.
- `docs/2026-10-19_object-storage.html`, `docs/2026-10-19_sla-object-storage.html` — produit et SLA Object Storage.
- `docs/2026-10-19_confidentialite.html` — politique de confidentialité.
