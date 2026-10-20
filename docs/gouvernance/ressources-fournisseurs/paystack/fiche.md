# Paystack — paiement des forfaits en Afrique (cartes, mobile money), filiale de Stripe

Vérifié le 19/10/2026. Entité contractante : selon le pays du marchand ; pour la Côte d'Ivoire, **Paystack Ivory Coast SARLU**, AfricaWorks, rue du 7 Décembre, Zone 4/C, Abidjan ([liste des affiliés, page Terms](https://paystack.com/terms)). Le contrat marchand publié (Merchant Services Agreement) est celui de **Paystack Payments Limited** (Nigeria, agréée par la Banque centrale du Nigeria). Droit applicable / tribunal : conditions d'utilisation du site : **droit nigérian, arbitrage à Lagos (LMDC)** ; politique de confidentialité Côte d'Ivoire : **droit ivoirien (loi 2013-450), tribunaux ivoiriens**. Contrat marchand propre à la Côte d'Ivoire : **non trouvé** (cherché : paystack.com/ci/terms, paystack.com/terms, recherche web).

Toutes les pages Paystack sont protégées par un anti-robot : aucune copie locale n'a pu être enregistrée ; les textes ont été lus dans un navigateur le 19/10/2026.

## Ce que Portia lui envoie
À chaque paiement (`extra/extensions/avatawork/paystack/src/Paystack.php`) : l'e-mail du client, le montant, la devise, l'adresse de retour et des métadonnées (identifiant de commande, code de forfait). Le client saisit sa carte ou son mobile money **sur la page Paystack** ; Portia ne voit pas ces données.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | [Terms (page unique : conditions d'utilisation, Merchant Services Agreement, DPA, sous-traitants, AUP, conditions IA)](https://paystack.com/terms) ; version Côte d'Ivoire : [paystack.com/ci/terms](https://paystack.com/ci/terms) (ne contient que la politique de confidentialité) | lien seul (anti-robot) |
| Politique d'usage acceptable / interdits | Section « Acceptable Use Policy » de [paystack.com/terms](https://paystack.com/terms) | lien seul |
| Politique de confidentialité | [Politique de confidentialité Côte d'Ivoire (FR)](https://paystack.com/ci/terms) ; [Merchant Privacy Policy CIV](https://paystack.com/merchant-privacy-civ) ; [Privacy & Cookie Policy (Nigeria)](https://paystack.com/terms) | lien seul |
| Accord de traitement des données (DPA / avenant RGPD) | Section « Data Processing Agreement » de [paystack.com/terms](https://paystack.com/terms) | lien seul |
| Liste des sous-traitants ultérieurs | Section « Service Providers, Sub-processors, and Affiliates » de [paystack.com/terms](https://paystack.com/terms) (date d'effet 20/08/2026 ; en Côte d'Ivoire : Ecobank et MTN pour le traitement des paiements) | lien seul |
| Trust center / page sécurité | [Compliance](https://paystack.com/compliance) ; [Secured by Paystack (CI)](https://paystack.com/ci/safe) | lien seul |
| Certifications et rapports | PCI DSS niveau 1 (prestataire de services, version 3.2 citée) ; ISO 27001:2022 ; ISO 27701 ; listé dans la base Visa des prestataires PCI ; licences des banques centrales du Nigeria et du Kenya | lien seul |
| Conditions propres à l'IA / aux modèles, licences | Section « AI Terms of Use » de [paystack.com/terms](https://paystack.com/terms) (fonctions IA du tableau de bord marchand) | lien seul |
| Engagement de service (SLA) / page de statut | Pas de SLA public trouvé (cherché : Terms, Compliance) ; les fonctions IA sont explicitement exclues des SLA ; page de statut liée au pied de page du site | lien seul |
| Contact DPO / sécurité / signalement d'abus | DPO : dpo@paystack.com ; adresse Abidjan ci-dessus ; autorité de contrôle CI : ARTCI | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Pour ses fonctions IA, Paystack dit interdire à ses fournisseurs de modèles d'utiliser les données pour entraîner leurs modèles publics. Paystack réutilise les données pour la fraude et la conformité (groupe Stripe). | [Terms, AI Terms §5.4](https://paystack.com/terms), [Politique CI §7.2.3](https://paystack.com/ci/terms) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Côte d'Ivoire : compte actif + 3 ans ; transactions **10 ans** (loi anti-blanchiment 2016-992) ; échanges avec le support 5 ans ; conversations avec l'assistant IA 6 mois. | [Politique CI §10.2](https://paystack.com/ci/terms) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Serveurs principaux chez **AWS en Irlande** ; support possible dans d'autres pays. Pas de choix. | [Politique CI §8.2](https://paystack.com/ci/terms) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | Transferts hors Côte d'Ivoire (Europe, États-Unis, autres) encadrés par des clauses contractuelles types et des évaluations ; partage possible avec Stripe (maison mère). | [Politique CI §7.2.3, §8](https://paystack.com/ci/terms) |
| Certifications | PCI DSS niveau 1 (3.2 citée), ISO 27001:2022, ISO 27701. | [Compliance](https://paystack.com/compliance) |
| Chiffrement en transit / au repos | AES-256 au repos, TLS en transit, clés en HSM (déclaratif). | [Politique CI §9.2](https://paystack.com/ci/terms) |
| Délai de notification d'une violation de données | Personnes concernées : au plus tard **72 heures** ; autorité nigériane (NDPC) : 72 heures. Délai envers le marchand dans le DPA : non chiffré (« promptement »). | [Privacy Policy](https://paystack.com/terms) |
| À qui appartiennent les résultats générés ? | Sans objet (sauf contenu de l'assistant IA du tableau de bord). | — |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Sans objet. | — |
| Limitation de responsabilité | DPA : frais payés sur 12 mois ; conditions d'utilisation : montant de la transaction ou 20 000 USD, le plus faible des deux. | [Terms](https://paystack.com/terms) |
| A-t-on le droit d'intégrer le service et de le revendre ? Répercuter ses règles ? | Oui, encaisser nos ventes est l'usage prévu ; respect de l'AUP et des activités restreintes ; obligation PCI pour le marchand ; Paystack peut exiger un audit de sécurité. | [Merchant Services Agreement](https://paystack.com/terms) |
| Âge minimum, contenus interdits, usages à haut risque | Services réservés aux 18 ans et plus ; liste d'activités restreintes dans l'AUP. | [Politique CI §14](https://paystack.com/ci/terms), [AUP](https://paystack.com/terms) |
| Marquage des contenus générés | Sans objet. | — |
| AI Act | Sans objet. | — |
| Spécifique | Paystack est le canal officiel de Stripe pour la Côte d'Ivoire (« Extended network » sur [stripe.com/global](https://stripe.com/global)). **Sénégal : non listé** sur les pages consultées (seuls Nigeria, Ghana, Afrique du Sud, Kenya, Côte d'Ivoire, Égypte apparaissent). | [Compliance (pays)](https://paystack.com/compliance), [Terms (affiliés)](https://paystack.com/terms) |

## Points d'attention pour Portia
- **Obtenir le contrat marchand applicable à Paystack Ivory Coast** lors de l'ouverture du compte (celui publié est nigérian) et vérifier le droit applicable ; le garder daté dans ce dossier.
- Paystack CI est **responsable de traitement** pour la plupart des données (KYC, lutte anti-blanchiment) et sous-traitant pour le reste : le dire dans notre politique de confidentialité, avec la durée de 10 ans pour les transactions.
- Aucun agrément de la BCEAO cité publiquement pour la Côte d'Ivoire (seuls Nigeria et Kenya) : à demander à Paystack si un client ou un auditeur pose la question.
- Les clients sénégalais ne sont pas couverts par une entité Paystack locale d'après les pages consultées : vérifier que les cartes et mobile money sénégalais passent par le compte ivoirien avant de promettre ce moyen de paiement.

## Fichiers du dossier
- Aucun fichier : toutes les pages renvoient une page anti-robot à un téléchargement direct. Liens seuls ci-dessus.
