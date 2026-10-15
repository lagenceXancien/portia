# US-133 — Contrats, SLA, coûts et DPA à récupérer auprès du vendeur

À l'attention du vendeur. Préparé le 2026-09-30 par le développement.

Cette page est une demande. **Aucun document contractuel n'a été remis à ce
jour** : toutes les cases sont vides. Le code ne contient ni contrat, ni
tarif, ni accord de traitement des données ; il montre seulement quels
services sont appelés.

La liste vient de
[EXTERNAL-SUPPLIERS.md](../../developer/EXTERNAL-SUPPLIERS.md), vérifiée
contre le code. Un fournisseur présent dans le code n'est pas forcément
utilisé en production : la première colonne à remplir est « utilisé ».

## Ce qui est demandé pour chaque fournisseur

| Élément | Précision |
| --- | --- |
| Utilisé en production | oui ou non ; depuis quand |
| Compte | titulaire du compte, adresse de connexion, qui le transfère à l'acquéreur |
| Contrat | conditions acceptées ou contrat signé, avec sa date |
| SLA | engagement de disponibilité, s'il existe |
| Conditions | limites d'usage, quotas, clauses sur l'usage des données pour l'entraînement |
| Réversibilité | préavis, export des données, transfert du compte en cas de cession |
| DPA | accord de traitement des données signé ; lieu de traitement ; sous-traitants ultérieurs |
| Coûts | tarif, dépense mensuelle réelle des douze derniers mois, plafond de facturation |

## Liste par fournisseur

Une ligne par fournisseur. « Remis » renvoie au document reçu, à ranger
dans un dossier hors du dépôt.


### Modèles de langage

| Fournisseur | Utilisé | Contrat | SLA | Conditions | Réversibilité | DPA | Coûts | Remis |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| OpenAI | | | | | | | | |
| Anthropic | | | | | | | | |
| xAI | | | | | | | | |
| Cohere | | | | | | | | |
| OpenRouter ou autre serveur compatible, si utilisé | | | | | | | | |

### Image, vidéo, musique, voix

| Fournisseur | Utilisé | Contrat | SLA | Conditions | Réversibilité | DPA | Coûts | Remis |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| FalAI | | | | | | | | |
| Luma | | | | | | | | |
| Stability AI | | | | | | | | |
| ClipDrop | | | | | | | | |
| AI/ML API | | | | | | | | |
| ElevenLabs | | | | | | | | |
| Speechify | | | | | | | | |
| Google Cloud, synthèse vocale | | | | | | | | |
| Microsoft Azure Speech | | | | | | | | |

### Recherche web

| Fournisseur | Utilisé | Contrat | SLA | Conditions | Réversibilité | DPA | Coûts | Remis |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Firecrawl | | | | | | | | |
| Serper | | | | | | | | |
| SearchAPI | | | | | | | | |

### Paiement

| Fournisseur | Utilisé | Contrat | SLA | Conditions | Réversibilité | DPA | Coûts | Remis |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Stripe | | | | | | | | |
| PayPal | | | | | | | | |
| Paystack | | | | | | | | |

### Courriel et marketing

| Fournisseur | Utilisé | Contrat | SLA | Conditions | Réversibilité | DPA | Coûts | Remis |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Prestataire SMTP utilisé en production | | | | | | | | |
| Loops | | | | | | | | |

### Identité et anti-abus

| Fournisseur | Utilisé | Contrat | SLA | Conditions | Réversibilité | DPA | Coûts | Remis |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Google, connexion et reCAPTCHA | | | | | | | | |
| LinkedIn, connexion | | | | | | | | |
| GitHub, connexion | | | | | | | | |

### Données annexes

| Fournisseur | Utilisé | Contrat | SLA | Conditions | Réversibilité | DPA | Coûts | Remis |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| freeipapi.com | | | | | | | | |
| currencyapi.com | | | | | | | | |

### Hébergement et stockage

| Fournisseur | Utilisé | Contrat | SLA | Conditions | Réversibilité | DPA | Coûts | Remis |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Hébergeur de production | | | | | | | | |
| Stockage objet, s'il existe | | | | | | | | |
| Registraire du nom de domaine | | | | | | | | |

### Navigateur

| Fournisseur | Utilisé | Contrat | SLA | Conditions | Réversibilité | DPA | Coûts | Remis |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Google Fonts | | | | | | | | |
| Google Tag Manager et Analytics, si activés | | | | | | | | |
| Intercom, si activé | | | | | | | | |
| OneSignal, si activé | | | | | | | | |

34 lignes. Les documents remis contiennent des données commerciales : ils
ne doivent pas être versés dans ce dépôt. Seul leur état, reçu ou non, y
est suivi.

## Priorités

| Priorité | Fournisseurs | Raison |
| --- | --- | --- |
| 1 | fournisseurs de modèles de langage, prestataire de paiement, prestataire SMTP, hébergeur | sans eux le produit ou le chiffre d'affaires s'arrête |
| 2 | tous ceux qui reçoivent des données personnelles | un DPA est nécessaire pour chacun ; voir EXTERNAL-SUPPLIERS.md, paragraphe 8 |
| 3 | les autres | coûts et réversibilité |

## Questions au vendeur

| Question | Pourquoi |
| --- | --- |
| Quels fournisseurs sont réellement configurés en production ? | le code en prend 40 en charge ; la production en utilise sans doute moins |
| Les comptes sont-ils au nom de la société ou d'une personne ? | un compte personnel ne se transfère pas toujours |
| Des clés de fournisseurs sont-elles partagées avec d'autres produits du vendeur ? | elles devraient alors être renouvelées à la cession |
| Les fournisseurs d'IA sont-ils réglés pour ne pas entraîner leurs modèles sur les données des utilisateurs ? | engagement à reprendre par l'acquéreur |
| Quel prestataire envoie les courriels, avec quel domaine d'expédition ? | les enregistrements SPF, DKIM et DMARC en dépendent |
| Les transferts hors de l'Union européenne sont-ils encadrés ? | la plupart de ces fournisseurs sont américains |

## Suivi

| | Nom | Date |
| --- | --- | --- |
| Demande transmise au vendeur : | | |
| Réponse reçue : | | |
| Documents rattachés et vérifiés : | | |
