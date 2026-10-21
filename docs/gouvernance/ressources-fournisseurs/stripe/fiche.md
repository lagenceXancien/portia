# Stripe — paiement des forfaits par carte (abonnements et achats ponctuels)

Vérifié le 19/10/2026. Entité contractante : pour un compte ouvert en Europe/Moyen-Orient/Afrique, **Stripe Payments Europe, Limited** (Irlande) ; **Stripe ne propose pas l'ouverture de compte en Côte d'Ivoire ni au Sénégal** (voir ci-dessous). Droit applicable / tribunal : **droit irlandais, arbitrage CCI à Dublin**, tribunaux irlandais pour ce qui ne peut pas être arbitré ([Services Agreement, §12–13](https://stripe.com/legal/ssa), version du 28/09/2026).

## Ce que Portia lui envoie
À chaque achat : un « client » Stripe (e-mail et nom du compte Portia), le forfait, le montant, la devise, l'identifiant de commande en métadonnée. Le numéro de carte est saisi **sur la page Stripe Checkout ou dans le champ Stripe intégré**, jamais sur les serveurs de Portia (`src/Billing/Infrastructure/Payments/Gateways/Stripe/Stripe.php`). Stripe renvoie ensuite les événements de paiement par webhook.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | [Stripe Services Agreement](https://stripe.com/legal/ssa) | `docs/2026-10-19_services-agreement.html` |
| Politique d'usage acceptable / interdits | [Prohibited and Restricted Businesses](https://stripe.com/legal/restricted-businesses) | `docs/2026-10-19_activites-interdites.html` |
| Politique de confidentialité | [Privacy Policy](https://stripe.com/privacy) ; [Privacy Center](https://stripe.com/legal/privacy-center) | `docs/2026-10-19_confidentialite.html`, `docs/2026-10-19_privacy-centre.html` |
| Accord de traitement des données (DPA / avenant RGPD) | [Data Processing Agreement](https://stripe.com/legal/dpa) (mise à jour 28/09/2026) ; [Data Transfers Addendum](https://stripe.com/legal/dta) | `docs/2026-10-19_dpa.html` |
| Liste des sous-traitants ultérieurs | [Service Providers, Sub-processors & Affiliates](https://stripe.com/legal/service-providers) | `docs/2026-10-19_sous-traitants.html` |
| Trust center / page sécurité | [Security at Stripe](https://docs.stripe.com/security) ; [Integration security guide](https://docs.stripe.com/security/guide) | `docs/2026-10-19_securite.html`, `docs/2026-10-19_pci-docs.html` |
| Certifications et rapports | PCI DSS Service Provider niveau 1 ; SOC 1 et SOC 2 Type II (sur demande) ; [SOC 3 public](https://docs.stripecdn.com/ebe9bebbdc5210a59ca18de4917ff3b152961a83fa3a98fbb81c758792472389.pdf) ; certifié Data Privacy Framework, CBPR/PRP | `docs/2026-10-19_rapport-soc3.pdf` |
| Conditions propres à l'IA / aux modèles, licences | Sans objet pour le paiement | — |
| Engagement de service (SLA) / page de statut | Pas de SLA public pour l'offre standard (non trouvé, cherché : SSA, docs sécurité) ; [status.stripe.com](https://status.stripe.com/) | lien seul |
| Contact DPO / sécurité / signalement d'abus | DPO : via le [Privacy Center](https://stripe.com/legal/privacy-center) ; bug bounty : [HackerOne](https://hackerone.com/stripe) | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Stripe est **responsable indépendant** pour ses propres finalités (lutte contre la fraude, conformité, amélioration des produits) : il réutilise les données de paiement dans ce cadre. Pas d'option pour l'empêcher. | [DPA](https://stripe.com/legal/dpa), [SSA §4.5](https://stripe.com/legal/ssa) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | En fin de contrat : suppression ou restitution au choix de l'utilisateur, sauf conservation exigée par la loi (obligations financières et anti-blanchiment). | [DPA](https://stripe.com/legal/dpa) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Données transférées à Stripe, LLC aux **États-Unis** puis possiblement à ses affiliés et sous-traitants ; pas de choix de région. Coffre des cartes isolé chez AWS. | [DPA](https://stripe.com/legal/dpa), [Security](https://docs.stripe.com/security) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | Data Privacy Framework (UE, R.-U., Suisse) + SCC modules 1, 2, 3 + avenant britannique (Data Transfers Addendum). | [DPA](https://stripe.com/legal/dpa), [DTA](https://stripe.com/legal/dta) |
| Certifications | PCI DSS niveau 1 (audit annuel par un QSA) ; SOC 1 / SOC 2 Type II annuels sur demande ; SOC 3 public ; aligné NIST CSF ; pas d'ISO 27001 mentionné sur la page. | [Security](https://docs.stripe.com/security) |
| Chiffrement en transit / au repos | TLS 1.2 minimum, HSTS ; numéros de carte chiffrés AES-256, clés sur machines séparées ; mTLS en interne. | [Security](https://docs.stripe.com/security) |
| Délai de notification d'une violation de données | Sans retard injustifié et **au plus tard 48 heures** pour les données RGPD / UK GDPR. | [DPA](https://stripe.com/legal/dpa) |
| À qui appartiennent les résultats générés ? | Sans objet. | — |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Sans objet. | — |
| Limitation de responsabilité | Total des frais payés à Stripe sur les 12 mois précédents (hors frais refacturés) ; ne limite pas ce que le marchand doit (frais, amendes des réseaux, taxes). | [SSA §8.4](https://stripe.com/legal/ssa) |
| A-t-on le droit d'intégrer le service et de le revendre ? Répercuter ses règles ? | Oui, c'est l'usage normal (encaisser nos propres ventes). Interdit d'encaisser pour le compte de tiers sans Stripe Connect. Activités interdites ou restreintes à respecter (les contenus pour adultes, y compris générés par IA, sont interdits). | [SSA §1.2](https://stripe.com/legal/ssa), [Restricted businesses](https://stripe.com/legal/restricted-businesses) |
| Âge minimum, contenus interdits, usages à haut risque | Voir la liste des activités interdites et restreintes ; Stripe peut suspendre le compte. | [Restricted businesses](https://stripe.com/legal/restricted-businesses) |
| Marquage des contenus générés | Sans objet. | — |
| AI Act | Sans objet. | — |
| Spécifique | **Disponibilité pays** : la page « global » liste la Côte d'Ivoire seulement en « Extended network » (renvoi vers Paystack) ; le Sénégal n'est pas listé. Une entité ivoirienne ou sénégalaise ne peut pas ouvrir de compte Stripe direct. | [Stripe global](https://stripe.com/global) |

## Points d'attention pour Portia
- **Quel compte Stripe est utilisé ?** Il doit appartenir à une entité d'un pays pris en charge (par ex. une société dans l'UE). Pour une facturation depuis la Côte d'Ivoire, le canal prévu par Stripe est **Paystack** (voir `../paystack/`). À clarifier avant la mise en service payante.
- Grâce à Checkout / champ Stripe intégré, Portia relève du questionnaire PCI le plus léger (SAQ A) : ne jamais faire transiter de numéro de carte par nos serveurs ni nos journaux. Remplir le questionnaire PCI dans le tableau de bord Stripe.
- Stripe est à la fois sous-traitant et responsable indépendant : le mentionner tel quel dans notre politique de confidentialité (transfert aux États-Unis, finalités antifraude de Stripe).
- Portia vend de la génération d'images et de vidéos : Stripe interdit les contenus pour adultes « y compris générés par IA ». Nos filtres de contenu protègent aussi le compte marchand.
- S'abonner aux alertes de changement de sous-traitants (préavis de 30 jours seulement pour les abonnés).
- Demander les rapports SOC 2 Type II si un client grand compte pose la question (via le support, compte connecté).

## Fichiers du dossier
- `docs/2026-10-19_services-agreement.html` — Stripe Services Agreement (entités, droit, plafond).
- `docs/2026-10-19_dpa.html` — Data Processing Agreement.
- `docs/2026-10-19_sous-traitants.html` — prestataires, sous-traitants et affiliés.
- `docs/2026-10-19_confidentialite.html`, `docs/2026-10-19_privacy-centre.html` — politique et centre de confidentialité.
- `docs/2026-10-19_activites-interdites.html` — activités interdites et restreintes.
- `docs/2026-10-19_pays-disponibles.html` — pays où Stripe est disponible.
- `docs/2026-10-19_securite.html` — page sécurité (PCI, SOC, chiffrement).
- `docs/2026-10-19_pci-docs.html` — guide de sécurité de l'intégration (PCI côté marchand).
- `docs/2026-10-19_rapport-soc3.pdf` — rapport SOC 3 public.
