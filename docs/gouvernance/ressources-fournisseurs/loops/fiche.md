# Loops (loops.so) — envoi d'e-mails marketing et synchronisation de la liste des contacts

Vérifié le 19/10/2026. Entité contractante : **Astrodon Corporation** (« Loops »), États-Unis ([sous-traitants](https://loops.so/subprocessors), [confidentialité](https://loops.so/privacy)). Droit applicable / tribunal : **droit de l'État du Delaware, tribunaux d'État ou fédéraux du Delaware** ([conditions](https://loops.so/terms), mises à jour le 15/12/2025).

## Ce que Portia lui envoie
L'extension `extra/extensions/avatawork/loops` pousse chaque compte vers `POST /v1/contacts/update` : **e-mail, prénom, nom, identifiant utilisateur**, et selon le réglage la source, le statut d'abonnement et le groupe (forfait). Pas de contenu de conversation ni de fichier. Les e-mails transactionnels de Portia ne passent pas par Loops dans le code actuel.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | [Terms of Service](https://loops.so/terms) | `docs/2026-10-19_conditions.html` |
| Politique d'usage acceptable / interdits | Section « Acceptable Use Policy » des [Terms](https://loops.so/terms) (pas de page AUP séparée : `/aup` et `/acceptable-use-policy` = 404) ; bonnes pratiques : [Deliverability](https://loops.so/docs/deliverability) | dans `docs/2026-10-19_conditions.html` |
| Politique de confidentialité | [Privacy Policy](https://loops.so/privacy) | `docs/2026-10-19_confidentialite.html` |
| Accord de traitement des données (DPA / avenant RGPD) | [Data Processing Agreement](https://loops.so/dpa) (06/02/2025 ; s'applique par simple usage) | `docs/2026-10-19_dpa.html` |
| Liste des sous-traitants ultérieurs | [Subprocessors](https://loops.so/subprocessors) : AWS, Amplitude, Atlas, ClickHouse, Cloudflare, Datadog, Google, **People Data Labs (enrichissement)**, **OpenAI (LLM)**, Stripe, Slack — tous aux États-Unis | `docs/2026-10-19_sous-traitants.html` |
| Trust center / page sécurité | [trust.oneleet.com/loops](https://trust.oneleet.com/loops) (rendu en JavaScript, non lisible hors navigateur) | lien seul |
| Certifications et rapports | SOC 2 annoncé (« Trust (SOC2) » dans le pied de page, audit terminé selon le [journal des changements](https://loops.so/changelog/markdown-and-more)) ; type et date du rapport : **non trouvés** ; rapport à demander via le trust center | lien seul |
| Conditions propres à l'IA / aux modèles, licences | Pas de conditions IA séparées ; OpenAI figure parmi les sous-traitants | — |
| Engagement de service (SLA) / page de statut | Pas de SLA public trouvé (cherché : Terms, DPA) ; [status.loops.so](https://status.loops.so) | lien seul |
| Contact DPO / sécurité / signalement d'abus | Adresse de contact dans les [Terms](https://loops.so/terms) et la [Privacy Policy](https://loops.so/privacy) | — |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non trouvé (cherché : Terms, Privacy, DPA). OpenAI est sous-traitant « LLM Processing » sans précision sur l'usage. | [Subprocessors](https://loops.so/subprocessors) |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Contacts et messages traités pour notre compte : restitués ou supprimés **sous 30 jours** après la fin du service ou sur demande écrite. Données du compte Loops : 12 mois après la clôture. | [DPA](https://loops.so/dpa), [Privacy](https://loops.so/privacy) |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | **États-Unis** (tous les sous-traitants listés). Pas de région UE. | [Subprocessors](https://loops.so/subprocessors) |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | SCC, décisions d'adéquation ou autre mécanisme légal ; Loops se dit inscrit au Data Privacy Framework. | [DPA](https://loops.so/dpa), [changelog](https://loops.so/changelog/markdown-and-more) |
| Certifications | SOC 2 (type non confirmé). Pas d'ISO trouvé. | [Trust center](https://trust.oneleet.com/loops) |
| Chiffrement en transit / au repos | Non détaillé publiquement (non trouvé, cherché : DPA, Privacy). | — |
| Délai de notification d'une violation de données | « Sans retard injustifié », conformément à l'article 33 du RGPD ; pas de délai chiffré. | [DPA](https://loops.so/dpa) |
| À qui appartiennent les résultats générés ? | Le contenu reste au client ; licence accordée à Loops pour fournir le service. | [Terms](https://loops.so/terms) |
| Garantie / indemnisation en cas de réclamation de droits d'auteur | Aucune ; le client garantit Loops pour son contenu. | [Terms](https://loops.so/terms) |
| Limitation de responsabilité | Exclusion des dommages indirects et de la perte de données ; voir Terms. | [Terms](https://loops.so/terms) |
| A-t-on le droit d'intégrer le service et de le revendre ? Répercuter ses règles ? | Usage interne (nos propres e-mails). Messages **uniquement avec permission** ; **listes achetées interdites** ; respect CAN-SPAM, loi canadienne anti-spam, RGPD. Le client est l'expéditeur légal. | [Terms, « Acceptable Use Policy »](https://loops.so/terms) |
| Âge minimum, contenus interdits, usages à haut risque | Spam, contenus illicites, pornographie, drogues interdits ; suspension possible. | [Terms](https://loops.so/terms) |
| Marquage des contenus générés | Sans objet. | — |
| AI Act | Sans objet. | — |
| Spécifique | Rebonds définitifs et plaintes supprimés automatiquement ; double opt-in disponible mais facultatif ; authentification du domaine d'envoi (SPF, DKIM) requise. | [Deliverability](https://loops.so/docs/deliverability), [Double opt-in](https://loops.so/docs/contacts/double-opt-in) |

## Points d'attention pour Portia
- Tous les comptes Portia sont copiés aux États-Unis avec nom et e-mail : il faut **une base légale pour le marketing** (consentement à l'inscription, case non pré-cochée pour l'UE) et synchroniser le statut `subscribed` réel ; mentionner Loops et le transfert dans notre politique de confidentialité.
- **People Data Labs** (enrichissement de profils) et **OpenAI** sont sous-traitants de Loops : demander à Loops si l'enrichissement s'applique à nos contacts et le désactiver si possible.
- Respecter la règle « pas de liste achetée, uniquement des contacts consentants » et activer le double opt-in pour les formulaires publics.
- Demander le rapport SOC 2 via le trust center avant de répondre à un questionnaire client.

## Fichiers du dossier
- `docs/2026-10-19_conditions.html` — Terms of Service (Delaware, anti-spam, section « Acceptable Use Policy »).
- `docs/2026-10-19_confidentialite.html` — Privacy Policy (Astrodon Corporation, conservation).
- `docs/2026-10-19_dpa.html` — Data Processing Agreement (30 jours, notification).
- `docs/2026-10-19_sous-traitants.html` — liste des sous-traitants (États-Unis).
