# US-160 à US-164 — Pièces juridiques à fournir par le vendeur

À l'attention du vendeur et du conseil juridique de l'acquéreur. Préparé le
2026-10-01 par le développement.

Ces cinq stories sont hors code. Le développement ne peut ni les produire,
ni les vérifier. Cette page rassemble ce qui est demandé, ce que le dépôt
montre, et un suivi de réception. **Aucune pièce n'a été remise à ce
jour.**

## Pièces demandées

| Story | Pièce | Précision |
| --- | --- | --- |
| US-160 | Extrait RCCM de l'entité vendeuse | récent ; ou mention que le vendeur est une personne physique |
| US-161 | Attestation d'identification signée | relie le compte GitHub `@yvesZIO10` à la personne nommée dans l'audit ; précise si elle est l'auteur unique ou le représentant légal |
| US-162 | Déclaration de titularité et chaîne de cession | qui détient les droits sur le code, depuis l'auteur jusqu'au vendeur ; si une société : dénomination, RCCM, date du transfert, acte de cession interne |
| US-163 | Statut de la marque « Avatawork » | réponse écrite parmi : dépôt OAPI en cours, marque déposée et référence, absence de dépôt |
| US-164 | Certificat de dépôt, ou déclaration de non-dépôt | selon la réponse à US-163 ; en cas de non-dépôt, évaluation du risque par le conseil de l'acquéreur |

## Ce que le dépôt montre

Ces constats sont des faits techniques, pas des éléments de preuve
juridique.

| Point | Constat |
| --- | --- |
| Mention de droits dans le dépôt | fichier `LICENSE` : « Copyright (c) 2026 Avatawork. All rights reserved. », licence propriétaire ; `composer.json` : auteur « Avatawork Team » |
| Nom du titulaire | « Avatawork » n'est ni une personne ni une société identifiée dans le dépôt |
| Auteurs des commits | historique d'origine non repris ; le dépôt actuel commence par un import. L'audit attribuait 100 % du code d'origine à `@yvesZIO10` |
| Lignée du code | le produit dérive d'un logiciel commercial tiers (le socle d'origine) ; sa licence d'utilisation et ce qu'elle autorise en matière de modification et de revente font partie de la chaîne de titularité à établir |
| Marque dans le produit | aucun `®` ; `™` sur trois noms de fonctions, jamais sur « Avatawork » : voir [US-165](US-165-trademark-symbols.md) |
| Nom de domaine | `avatawork.com` apparaît dans des liens ; son titulaire n'est pas connu du dépôt |
| Dépendances tierces | licences inventoriées et conformes à une exploitation propriétaire, sous réserve de la confirmation [US-124](US-124-licence-confirmation-request.md) |

## Points d'attention pour le conseil

| Point | Pourquoi |
| --- | --- |
| Licence du socle d'origine | si le code dérive d'une licence commerciale, la cession doit la respecter ou l'écarter : question à poser explicitement au vendeur |
| Contributeurs autres que l'auteur | l'import et la mise en conteneur ont été faits par un second compte ; la remédiation par un troisième. Leurs travaux doivent entrer dans la chaîne de cession |
| Marque et nom de domaine | un nom non déposé peut être déposé par un tiers ; le domaine doit être transféré avec le produit |
| Noms de fonctions portant `™` | leur disponibilité n'a pas été vérifiée |

## Suivi de réception

| Story | Pièce | Reçue le | Vérifiée par | Rangée dans |
| --- | --- | --- | --- | --- |
| US-160 | RCCM | | | |
| US-161 | Attestation d'identification | | | |
| US-162 | Déclaration de titularité et actes | | | |
| US-163 | Statut de la marque | | | |
| US-164 | Certificat ou déclaration de non-dépôt | | | |

Les pièces reçues contiennent des données personnelles et commerciales :
elles se rangent hors du dépôt. Seul leur état de réception est suivi ici.
