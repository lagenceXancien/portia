# PayPal — moyen de paiement des forfaits (compte PayPal ou carte via PayPal)

Vérifié le 19/10/2026. Entité contractante : pour un compte ouvert en Côte d'Ivoire, **PayPal Pte. Ltd.**, 5 Temasek Boulevard #09-01, Suntec Tower Five, Singapour ([User Agreement CI](https://www.paypal.com/ci/legalhub/useragreement-full), mis à jour le 28/05/2026). Pour un compte dans l'UE, ce serait PayPal (Europe) S.à r.l. et Cie, S.C.A. (Luxembourg). Droit applicable / tribunal : **droit de Singapour, tribunaux de Singapour** (version CI).

## Ce que Portia lui envoie
À chaque achat (`src/Billing/Infrastructure/Payments/Gateways/PayPal/PayPal.php`, API Orders v2 et abonnements) : nom du forfait, montant, devise, adresses de retour, nom de marque. Le client se connecte et paie **sur PayPal** ; Portia reçoit le statut par webhook. Pas de données de carte chez Portia.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | [User Agreement Côte d'Ivoire](https://www.paypal.com/ci/legalhub/useragreement-full) ; [User Agreement États-Unis](https://www.paypal.com/us/legalhub/useragreement-full) (comparaison) ; cartes en direct : [Online Card Payment Services Agreement](https://www.paypal.com/us/legalhub/paypal/pocpsa-full) (non utilisé par Portia) | `docs/2026-10-19_conditions-utilisateur-ci.html`, `docs/2026-10-19_conditions-utilisateur-us.html` |
| Politique d'usage acceptable / interdits | [Acceptable Use Policy (CI)](https://www.paypal.com/ci/legalhub/acceptableuse-full) | `docs/2026-10-19_usage-acceptable-ci.html` |
| Politique de confidentialité | [Privacy Statement (CI)](https://www.paypal.com/ci/legalhub/privacy-full) ; [US](https://www.paypal.com/us/legalhub/privacy-full) | `docs/2026-10-19_confidentialite-ci.html`, `docs/2026-10-19_confidentialite-us.html` |
| Accord de traitement des données (DPA / avenant RGPD) | **Pas de DPA** : le User Agreement prévoit que PayPal et le vendeur sont **responsables de traitement indépendants** (section « Your use (as a seller) of personal data; Data protection laws ») | dans `docs/2026-10-19_conditions-utilisateur-ci.html` |
| Liste des sous-traitants ultérieurs | Non trouvé (cherché : legal hub, Privacy Statement) ; le Privacy Statement décrit des catégories de destinataires | — |
| Trust center / page sécurité | [PayPal Trust Center / compliance reports](https://www.paypal.com/us/compliancereports/home) (documents sur demande) | lien seul |
| Certifications et rapports | PCI DSS niveau 1 prestataire de services ; attestation (AoC), ISO 27001 et rapports SOC disponibles **sur demande** dans le Trust Center ; l'AoC publiée est en version 3.2.1 d'après PayPal | lien seul |
| Conditions propres à l'IA / aux modèles, licences | Sans objet | — |
| Engagement de service (SLA) / page de statut | Pas de SLA public (non trouvé, cherché : User Agreement) ; page de statut : non vérifiée | lien seul |
| Contact DPO / sécurité / signalement d'abus | Formulaire « Contact Online » par pays dans le Privacy Statement ; courrier légal : adresse de Singapour ci-dessus | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | PayPal est responsable indépendant : il utilise les données de paiement pour ses propres fins (fraude, risque, marketing selon sa politique). Pas d'engagement de non-réutilisation. | [User Agreement CI](https://www.paypal.com/ci/legalhub/useragreement-full), [Privacy Statement](https://www.paypal.com/ci/legalhub/privacy-full) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | « Aussi longtemps que nécessaire » selon la finalité et les obligations légales (anti-blanchiment, litiges). | [Privacy Statement](https://www.paypal.com/ci/legalhub/privacy-full) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | Pays non précisés ; transferts internationaux possibles. Pas de choix. | [Privacy Statement](https://www.paypal.com/ci/legalhub/privacy-full) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | Le Privacy Statement mentionne des garanties (clauses, dérogations) et, quand la loi le permet, l'accord de l'utilisateur aux transferts. | [Privacy Statement](https://www.paypal.com/ci/legalhub/privacy-full) |
| Certifications | PCI DSS niveau 1 ; ISO 27001 et SOC via le Trust Center (sur demande). | [Trust Center](https://www.paypal.com/us/compliancereports/home) |
| Chiffrement en transit / au repos | Non détaillé publiquement (non trouvé, cherché : User Agreement, Privacy Statement). | — |
| Délai de notification d'une violation de données | Non trouvé (pas de DPA). | — |
| À qui appartiennent les résultats générés ? | Sans objet. | — |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Sans objet. | — |
| Limitation de responsabilité | Exclusion des pertes de profits et dommages indirects ; responsabilité limitée aux « dommages directs » réels (section « Limitation of Liability »), pas de plafond chiffré. | [User Agreement CI](https://www.paypal.com/ci/legalhub/useragreement-full) |
| A-t-on le droit d'intégrer le service et de le revendre ? Répercuter ses règles ? | Oui pour vendre nos forfaits avec un compte Professionnel. PayPal peut **bloquer des fonds, limiter le compte ou constituer une réserve** selon ses critères de risque. Le vendeur doit respecter la loi sur les données de ses acheteurs. | [User Agreement CI, « Holds, Limitations and Reserves »](https://www.paypal.com/ci/legalhub/useragreement-full) |
| Âge minimum, contenus interdits, usages à haut risque | 18 ans ou majorité locale ; AUP : contenus illicites, certains contenus pour adultes, etc. | [User Agreement CI](https://www.paypal.com/ci/legalhub/useragreement-full), [AUP](https://www.paypal.com/ci/legalhub/acceptableuse-full) |
| Marquage des contenus générés | Sans objet. | — |
| AI Act | Sans objet. | — |
| Spécifique | Disponibilité en Côte d'Ivoire : PayPal indique que les services varient selon le pays et que certains pays ne permettent de recevoir de l'argent que via un partenaire local ; **réception et retrait pour un compte Professionnel ivoirien : à confirmer** (la page « Monde PayPal » ne s'affiche pas sans JavaScript). | [User Agreement CI](https://www.paypal.com/ci/legalhub/useragreement-full), [Monde PayPal](https://www.paypal.com/ci/webapps/mpp/country-worldwide) |

## Points d'attention pour Portia
- Vérifier sur le compte réel que le compte PayPal Professionnel utilisé **peut recevoir des paiements et les retirer** (pays du compte, banque liée). Sinon désactiver PayPal dans l'admin pour ne pas afficher un moyen de paiement qui échoue.
- PayPal n'est pas notre sous-traitant mais un **responsable indépendant** : notre politique de confidentialité doit l'indiquer et renvoyer vers la sienne.
- Risque de trésorerie : PayPal peut retenir des fonds ou limiter le compte sans préavis ; prévoir un autre moyen de paiement actif.
- Pas de DPA ni de délai de notification de violation : à noter dans l'analyse de risque si un client demande la liste de nos sous-traitants.

## Fichiers du dossier
- `docs/2026-10-19_conditions-utilisateur-ci.html` — User Agreement version Côte d'Ivoire (PayPal Pte. Ltd., droit de Singapour).
- `docs/2026-10-19_conditions-utilisateur-us.html` — User Agreement version États-Unis (pour comparaison).
- `docs/2026-10-19_confidentialite-ci.html`, `docs/2026-10-19_confidentialite-us.html` — Privacy Statement.
- `docs/2026-10-19_usage-acceptable-ci.html` — Acceptable Use Policy.
