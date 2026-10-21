# Composio — connecteurs des Agents (Gmail, Google Drive, Slack…)

Vérifié le 19/10/2026. Entité contractante : Sampark, Inc. (dba Composio), société du Delaware, San Francisco (États-Unis). Droit applicable / tribunal : conditions → droit du Delaware, tribunaux du Delaware ; DPA → droit de Californie, tribunaux du comté de San Francisco (les clauses types UE, elles, relèvent du droit irlandais).

## Ce que Portia lui envoie
Portia appelle `https://backend.composio.dev` : Composio garde les jetons OAuth des comptes connectés par nos utilisateurs (Gmail, Drive, Slack…) et exécute à leur place les actions des Agents (lire, chercher, envoyer un e-mail, créer un fichier). Le contenu des e-mails, documents et messages lus ou écrits transite donc par Composio, et il est **journalisé jusqu'à un an** par défaut.

## Documents de référence
| Document | Lien | Copie locale |
|---|---|---|
| Conditions d'utilisation (API / entreprise) | https://composio.dev/terms (en vigueur au 17/10/2026) | docs/2026-10-19_conditions.html |
| Politique d'usage acceptable / interdits | Dans les conditions (sections 3 « Fair Usage » et 4) | docs/2026-10-19_conditions.html |
| Politique de confidentialité | https://composio.dev/privacy (17/10/2026) | docs/2026-10-19_confidentialite.html |
| Accord de traitement des données (DPA / avenant RGPD) | https://composio.dev/legal/dpa (mis à jour le 17/10/2026) | docs/2026-10-19_dpa.html |
| Liste des sous-traitants ultérieurs | https://trust.composio.dev/subprocessors (page rendue en JavaScript, contenu non lisible sans navigateur) | — |
| Trust center / page sécurité | https://trust.composio.dev (Vanta, rendu en JavaScript) ; garde des jetons : https://docs.composio.dev/docs/security/token-custody ; billet sécurité : https://composio.dev/blog/two-questions-every-security-review-asks-us | docs/2026-10-19_garde-des-jetons.html, docs/2026-10-19_blog-securite.html |
| Certifications et rapports | SOC 2 Type II annoncé (billet du 09/09/2026), rapport sur le trust center ; tests d'intrusion « sur demande » | — |
| Conditions propres à l'IA / aux modèles, licences | Zéro conservation : https://docs.composio.dev/docs/security/zero-data-retention | docs/2026-10-19_zero-conservation.html |
| Engagement de service (SLA) / page de statut | Aucun SLA dans les conditions (service « as is ») ; statut : https://status.composio.dev | — |
| Contact DPO / sécurité / signalement d'abus | support@composio.dev (seule adresse publiée, pas de DPO nommé) | — |
| Incident de sécurité de mai 2026 | https://composio.dev/blog/composio-may-2026-security-incident | docs/2026-10-19_incident-mai-2026.html |

## Réponses rapides
| Question | Réponse | Source |
|---|---|---|
| Nos données servent-elles à entraîner ses modèles ? | Non pour le contenu des appels (« Payload Data ») ; oui possible pour les métadonnées dé-identifiées (outil, statut, durée). | Conditions §9 |
| Combien de temps garde-t-il les demandes, fichiers et résultats ? Option « zéro conservation » ? | Contenu des appels journalisé jusqu'à 1 an ; suppression sous 30 jours si l'organisation est supprimée ; fichiers échangés effacés après 24 h. Option « Zero Data Retention » (ZDR) payante, par projet, **hors** apps OAuth gérées par Composio sauf offre Enterprise, hors déclencheurs, bac à sable et fichiers. | Conditions, confidentialité, page ZDR |
| Où sont traitées et stockées les données ? Choix d'une région UE ? | États-Unis (Composio Cloud). Résidence UE seulement en auto-hébergement. Jetons chiffrés via AWS KMS. | Billet sécurité 09/09/2026 |
| Transferts hors UE : clauses types (SCC), Data Privacy Framework ? | SCC modules 2 et 3 + avenant UK et suisse intégrés au DPA ; DPF non mentionné. | DPA |
| Certifications | SOC 2 Type II (déclaré). ISO : non trouvé (cherché : site, DPA, billet sécurité, recherche web). | Billet sécurité |
| Chiffrement en transit / au repos | TLS ; jetons OAuth en AES-256-GCM avec chiffrement d'enveloppe (clé par projet, clé maîtresse AWS KMS) ; clé gérée par le client possible. | Page garde des jetons, billet incident |
| Délai de notification d'une violation de données | « Sans retard injustifié », sans délai chiffré. | DPA |
| À qui appartiennent les résultats générés ? | Au client (« User Content »), mais licence large accordée à Composio pour exploiter le service. | Conditions §8 |
| Garantie / indemnisation droits d'auteur | Aucune indemnisation de Composio prévue. | Conditions §10 |
| Limitation de responsabilité | Exclusion des dommages indirects ; pas de plafond chiffré. | Conditions |
| Droit d'intégrer et de revendre ? Répercuter ses règles ? | Revente et usage commercial des contenus du site exclus ; l'usage via API dans un produit est le cas d'usage visé mais aucune clause explicite de revente. Intégrations Google soumises à la Google API Services User Data Policy, YouTube à ses conditions. Composio peut citer notre nom et logo (§14). | Conditions §2, §14 |
| Âge minimum, contenus interdits, usages à haut risque | Âge : non trouvé. Interdits : spam, usurpation, exploitation de mineurs, usage abusif. | Conditions §4 |
| Marquage des contenus générés | Sans objet (pas de génération). | — |
| AI Act | Non trouvé (cherché : conditions, DPA, confidentialité). | — |
| Spécifique : données Google | Déclare respecter la Google API Services User Data Policy, y compris « Limited Use » (pas de pub, pas de revente, pas d'entraînement). Statut CASA de l'app OAuth gérée : non trouvé (le billet du 30/09/2026 l'évoque sans le confirmer). | Confidentialité §3 ; https://docs.composio.dev/kb/guide/platform-google-oauth |

## Points d'attention pour Portia
- **Incident de mai 2026** : intrusion du 21/05/2026, environ 0,3 % des connexions actives exposées (dont 12 Gmail), 5 241 clés API traitées comme compromises et supprimées. Composio a depuis retiré l'accès aux jetons par API et rechiffré. À documenter dans le registre des risques ; vérifier si une connexion Portia a été touchée.
- **Conservation d'un an** du contenu des e-mails et documents traités : activer la ZDR sur le projet Portia (offre payante) et, pour que Gmail/Drive soient couverts, utiliser **nos propres apps OAuth** (sinon il faut l'offre Enterprise). Avec nos apps, la vérification Google (et CASA pour les scopes Gmail restreints) devient notre charge.
- Le DPA se conclut **en l'acceptant dans le tableau de bord** (offres Pro et Enterprise), sans négociation possible. Vérifier qu'il a été accepté.
- Données aux États-Unis, notification de violation sans délai chiffré, aucun SLA, aucune indemnisation : à refléter dans nos propres conditions.
- Demander via le trust center le rapport SOC 2 Type II et la liste des sous-traitants (pages non lisibles sans navigateur).

## Fichiers du dossier
- docs/2026-10-19_conditions.html — conditions d'utilisation (17/10/2026)
- docs/2026-10-19_confidentialite.html — politique de confidentialité
- docs/2026-10-19_dpa.html — DPA avec SCC et mesures de sécurité
- docs/2026-10-19_zero-conservation.html — doc de l'option ZDR et ses exclusions
- docs/2026-10-19_garde-des-jetons.html — architecture de garde des jetons OAuth
- docs/2026-10-19_blog-securite.html — billet sécurité (hébergement US, SOC 2, chiffrement)
- docs/2026-10-19_incident-mai-2026.html — rapport d'incident de mai 2026 et mesures prises
