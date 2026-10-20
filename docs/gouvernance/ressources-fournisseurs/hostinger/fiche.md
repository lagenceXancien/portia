# Hostinger — hébergeur du serveur (VPS KVM) de la plateforme de recette et gestion du domaine

Vérifié le 19/10/2026. Entité contractante : **Hostinger International Ltd**, Larnaca (Chypre) — c'est l'entité prévue pour « tout autre pays » non listé, ce qui couvre la Côte d'Ivoire, le Sénégal et l'UE ([conditions générales](https://www.hostinger.com/legal/universal-terms-of-service-agreement), [liste des pays](https://www.hostinger.com/legal/list-of-countries)). Droit applicable / tribunal : **droit luxembourgeois, tribunaux du Luxembourg** (sauf règles impératives locales) ; les clauses types (SCC) du DPA relèvent du droit chypriote.

## Ce que Portia lui envoie
Tout : le serveur Hostinger fait tourner Portia. Il stocke la base de données (comptes, conversations, documents, prompts, résultats générés, journaux), les fichiers téléversés, les clés et le fichier `.env`. Hostinger est donc **sous-traitant de rang 1 pour l'ensemble des données personnelles** de Portia. Il gère aussi le domaine et ses enregistrements DNS.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | [Universal Terms of Service](https://www.hostinger.com/legal/universal-terms-of-service-agreement) ; [Hosting agreement](https://www.hostinger.com/legal/hosting-agreement) (inclut VPS) ; [Domain registration agreement](https://www.hostinger.com/legal/domain-name-registration-agreement) | `docs/2026-10-19_conditions-generales.html`, `docs/2026-10-19_contrat-hebergement.html`, `docs/2026-10-19_contrat-enregistrement-domaine.html` |
| Politique d'usage acceptable / interdits | Pas de page « AUP » séparée (`/legal/acceptable-use-policy` = 404). Interdits dans les conditions générales et le contrat d'hébergement ; [Abuse handling policy](https://www.hostinger.com/legal/abuse-policy) | `docs/2026-10-19_politique-abus.html` |
| Politique de confidentialité | [Privacy policy](https://www.hostinger.com/legal/privacy-policy) | `docs/2026-10-19_confidentialite.html` |
| Accord de traitement des données (DPA / avenant RGPD) | [Data processing addendum](https://www.hostinger.com/legal/dpa) (s'applique par référence, pas de signature) | `docs/2026-10-19_dpa.html` |
| Liste des sous-traitants ultérieurs | Annexe 3 du DPA : AWS EMEA, Google Cloud EMEA, Cloudflare, MailChannels, Proofpoint, Anthropic Ireland, spectra tech UAB, Vonage B.V. | dans `docs/2026-10-19_dpa.html` |
| Trust center / page sécurité | [trust.hostinger.com](https://trust.hostinger.com/) (page protégée par un anti-robot, lue en ligne) ; [Information security policy](https://www.hostinger.com/legal/security-policy) ; [Technologie](https://www.hostinger.com/technology) | `docs/2026-10-19_politique-securite.html`, `docs/2026-10-19_technologie.html` |
| Certifications et rapports | ISO/IEC 27001:2022 et PCI DSS v4.0.1 annoncés sur le trust center ; certificat et documents « privés » à demander via « Get access » / « Ask for information » du trust center | lien seul |
| Conditions propres à l'IA / aux modèles, licences | [Special terms (AI Builder)](https://www.hostinger.com/legal/special-terms) — ne concerne pas le VPS | `docs/2026-10-19_conditions-speciales.html` |
| Engagement de service (SLA) / page de statut | 99,9 % de disponibilité mensuelle, avoir de 5 % du mois, à réclamer sous 30 jours (contrat d'hébergement, section 7) ; [statuspage.hostinger.com](https://statuspage.hostinger.com/) | `docs/2026-10-19_contrat-hebergement.html` |
| Contact DPO / sécurité / signalement d'abus | [Responsible disclosure / bug bounty](https://www.hostinger.com/legal/responsible-disclosure-policy) ; abus : formulaire « Report abuse » ; DPO : coordonnées dans la politique de confidentialité | `docs/2026-10-19_divulgation-responsable.html` |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Sans objet pour un VPS : Hostinger héberge, il ne traite pas le contenu. Il agit en sous-traitant (« Processor ») pour les données du client. | [DPA §2.1](https://www.hostinger.com/legal/dpa) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Tant que le service est actif. Après la fin du contrat, suppression **30 jours** après la date de résiliation ; pas de restitution organisée, il faut exporter avant. | [DPA §11](https://www.hostinger.com/legal/dpa), [Hosting agreement §3](https://www.hostinger.com/legal/hosting-agreement) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Région choisie à la commande du VPS : France, Allemagne, Lituanie, Royaume-Uni pour l'Europe (aussi Inde, Indonésie, Malaisie, USA, Brésil). Fixe ensuite (déménager = sauvegarder puis réinstaller). **Région du VPS de recette : à vérifier dans le panneau Hostinger.** | [Emplacements des serveurs](https://www.hostinger.com/support/1583267-where-are-hostinger-servers-located/) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | SCC UE 2021/914 (modules 2 et 3) + avenant britannique. Le DPA prévient que les données « peuvent être traitées hors du pays d'origine » (sous-traitants US : AWS, Google, Cloudflare, Anthropic…). | [DPA §2.2, §9](https://www.hostinger.com/legal/dpa) |
| Certifications | ISO/IEC 27001:2022 (périmètre non précisé publiquement), PCI DSS v4.0.1. Pas de SOC 2 mentionné. | [Trust center](https://trust.hostinger.com/), [Security policy](https://www.hostinger.com/legal/security-policy) |
| Chiffrement en transit / au repos | Annexe 2 du DPA : chiffrement des données personnelles au repos, protection DDoS ; « Disk Encryption » listé au trust center sans détail. Sur un VPS, **la configuration (TLS, chiffrement applicatif) relève du client** (DPA §4.2). | [DPA annexe 2](https://www.hostinger.com/legal/dpa) |
| Délai de notification d'une violation de données | « Sans retard injustifié », sans délai en heures. | [DPA §7.1](https://www.hostinger.com/legal/dpa) |
| À qui appartiennent les résultats générés ? | Sans objet (hébergement). Le contenu reste au client. | [Conditions générales](https://www.hostinger.com/legal/universal-terms-of-service-agreement) |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Aucune ; c'est l'inverse : le client garantit Hostinger pour son contenu. | [Conditions générales](https://www.hostinger.com/legal/universal-terms-of-service-agreement) |
| Limitation de responsabilité | Le plus faible de : frais payés sur 12 mois **ou 10 000 €**. | [Conditions générales](https://www.hostinger.com/legal/universal-terms-of-service-agreement) |
| A-t-on le droit d'intégrer le service et de le revendre ? Répercuter ses règles ? | Oui pour héberger notre propre SaaS. Le client reste responsable du contenu de ses utilisateurs ; Hostinger peut suspendre en cas d'abus (spam, relais ouvert, contenu illicite). | [Hosting agreement §4](https://www.hostinger.com/legal/hosting-agreement), [Abuse policy](https://www.hostinger.com/legal/abuse-policy) |
| Âge minimum, contenus interdits, usages à haut risque | Contenus illicites, spam, attaques, relais de messagerie ouverts, DNS récursif public, etc. Revue initiale d'un signalement d'abus visée sous 24 h. | [Abuse policy](https://www.hostinger.com/legal/abuse-policy) |
| Marquage des contenus générés | Sans objet. | — |
| AI Act | Sans objet pour le VPS. Hostinger utilise Anthropic comme sous-traitant (assistant IA du panneau). | [DPA annexe 3](https://www.hostinger.com/legal/dpa) |
| Spécifique | Accès d'Hostinger aux données : « dans certains cas limités », analyse forensique après compromission, support pouvant modifier le contenu. Sauvegardes Hostinger : **hebdomadaires, 2 semaines conservées, « à titre de courtoisie »**, sans engagement. | [Hosting agreement §4, §9](https://www.hostinger.com/legal/hosting-agreement) |

## Points d'attention pour Portia
- Hostinger porte **toutes** les données de Portia : il doit figurer au registre des traitements comme sous-traitant principal. Le DPA s'applique sans signature ; en garder la version datée (copie locale).
- **Vérifier la région du VPS** (idéalement France ou Allemagne) et l'écrire dans le registre ; elle ne peut pas être changée sans réinstallation.
- Les sauvegardes Hostinger ne sont pas un engagement : la sauvegarde chiffrée nocturne vers Scaleway (voir `../scaleway/`) est la vraie protection. Le contrat dit explicitement que le client doit garder ses propres copies.
- Responsabilité plafonnée à 10 000 € maximum : insuffisant si la plateforme héberge des clients professionnels — à refléter dans nos propres conditions (plafond aligné) et dans l'assurance cyber.
- Sous-traitants américains (AWS, Google, Cloudflare, Anthropic) dans la chaîne : transferts hors UE couverts par les SCC, à mentionner dans notre politique de confidentialité.
- Le rapport ISO 27001 et les documents privés se demandent via le trust center ; utile pour un questionnaire client ou l'audit de sécurité.

## Fichiers du dossier
- `docs/2026-10-19_conditions-generales.html` — Universal Terms of Service (entités, droit luxembourgeois, plafond de responsabilité).
- `docs/2026-10-19_contrat-hebergement.html` — Hosting agreement (SLA 99,9 %, sauvegardes, suppression, interdits).
- `docs/2026-10-19_contrat-enregistrement-domaine.html` — contrat d'enregistrement de domaine (DNS).
- `docs/2026-10-19_dpa.html` — Data processing addendum avec la liste des sous-traitants.
- `docs/2026-10-19_confidentialite.html` — politique de confidentialité.
- `docs/2026-10-19_politique-securite.html` — politique de sécurité de l'information (ISO 27001:2022).
- `docs/2026-10-19_politique-abus.html` — traitement des signalements d'abus.
- `docs/2026-10-19_divulgation-responsable.html` — divulgation responsable et bug bounty.
- `docs/2026-10-19_liste-pays.html` — liste des pays par entité contractante.
- `docs/2026-10-19_emplacements-serveurs.html` — centres de données disponibles par offre.
- `docs/2026-10-19_technologie.html` — page technologie (infrastructure, disponibilité).
- `docs/2026-10-19_conditions-speciales.html` — conditions spéciales AI Builder (hors périmètre VPS, pour mémoire).
