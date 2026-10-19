# US-070 — Décision : fournisseur de stockage objet

**Statut dans la version fusionnée (branche `fusion/v51`) : reporté après l'ouverture du 28/10.** La version fusionnée garde les fichiers sur le disque du serveur (stockage local seulement) : le code S3 de la remédiation n'y est pas repris et la sonde du stockage objet a été retirée des contrôles de santé. Ce qui suit décrit la branche du lot 2. Voir [FUSION-V51.md](FUSION-V51.md).

Décision attendue de l'acquéreur avec le développement. Préparé le
2026-09-29.

## De quoi il s'agit

Les fichiers des utilisateurs doivent quitter le disque du serveur pour un
stockage objet privé. Le code livré (US-071 à US-076) fonctionne avec tout
fournisseur compatible S3 : le choix ne bloque pas le développement. Il
engage en revanche le coût, la localisation de données personnelles et la
capacité à changer de fournisseur.

## Ce que l'application demande au fournisseur

| Besoin | Obligatoire |
| --- | --- |
| Lecture, écriture, liste et suppression d'objets par l'API S3 | oui |
| URL signées (lecture) | oui |
| Bucket privé, sans ACL par objet | oui |
| Chiffrement au repos | oui |
| HTTPS | oui en production |
| Règles de cycle de vie | selon la décision US-073 |
| Versionnement, verrouillage d'objets | selon la décision US-073 |

## Comparatif

Tarifs publics relevés le 29/09/2026, hors taxes. Ils changent : les
confirmer par un devis avant de signer.

| | Amazon S3, Paris | Scaleway, Paris | OVHcloud | Cloudflare R2 |
| --- | --- | --- | --- | --- |
| Stockage standard, par Go et par mois | 0,024 USD | 0,01606 EUR multi-zones ; 0,00803 EUR une zone | **à confirmer** : non affiché sur la page publique consultée | 0,015 USD |
| Sortie de données vers Internet | 0,09 USD par Go, après 100 Go gratuits par mois | 0,01 EUR par Go, après 75 Go gratuits par mois | annoncée gratuite | gratuite |
| Requêtes | 0,0053 USD les 1 000 écritures ; 0,0042 USD les 10 000 lectures | incluses | annoncées gratuites | 4,50 USD le million d'écritures ; 0,36 USD le million de lectures |
| Disponibilité annoncée | crédits sous 99,9 % | 99,9 % en multi-zones | 99,99 % multi-zones ; 99,9 % une zone | non relevée |
| Durabilité annoncée | non relevée | onze neuf | onze neuf | non relevée |
| Siège du fournisseur | États-Unis | France | France | États-Unis |
| Localisation des données | région de Paris | Paris, Amsterdam, Varsovie | centres en France | juridiction « UE » à choisir à la création, non modifiable ensuite |
| Certifications annoncées | non relevées | ISO 27001, HDS | ISO 27001, 27017, 27018, 27701 | non relevées |
| Chiffrement au repos | en-tête `AES256` ou `aws:kms` | SSE-C, SSE-ONE, SSE-KMS | SSE-C ou SSE-OMK | en-tête `AES256` refusé ; chiffrement par défaut à confirmer |
| Versionnement | oui | oui | oui | **non** |
| Verrouillage d'objets | oui | oui | oui | **non** |
| Règles de cycle de vie | oui | oui | oui | oui |

Sources : grille tarifaire officielle AWS de la région `eu-west-3`
(publication du 28/09/2026) et contrat de niveau de service S3 ; pages
publiques Scaleway et OVHcloud ; documentation Cloudflare R2. Le tarif de
sortie AWS vient de sources tierces concordantes.

### Ordre de grandeur

Pour 500 Go stockés et 200 Go lus par mois :

| Fournisseur | Stockage | Sortie | Total mensuel |
| --- | --- | --- | --- |
| Amazon S3, Paris | 12,00 USD | 9,00 USD | environ 21 USD, hors requêtes |
| Scaleway, multi-zones | 8,03 EUR | 1,25 EUR | environ 9,30 EUR |
| Cloudflare R2 | 7,50 USD | 0 | environ 7,50 USD, hors requêtes |
| OVHcloud | à confirmer | 0 annoncé | à confirmer |

À ce volume, le coût n'est pas le critère décisif. La localisation, la
juridiction et la réversibilité pèsent davantage.

## Analyse

| Critère | Lecture |
| --- | --- |
| Données personnelles | Les fichiers contiennent des documents et des contenus générés d'utilisateurs. Un fournisseur dont le siège est aux États-Unis reste soumis au droit américain, même avec des données stockées en France. C'est un point à faire valider par le délégué à la protection des données. |
| Réversibilité | L'API S3 est commune aux quatre. La commande de migration livrée sait copier vers un autre bucket et en revenir, avec preuve par empreinte. Le coût de sortie conditionne le prix d'un départ : élevé chez AWS, faible ou nul ailleurs. |
| Fonctions | R2 n'offre ni versionnement ni verrouillage d'objets. Si la décision US-073 en demande, R2 est exclu. |
| Exploitation | Un service managé supprime la charge d'exploitation du stockage. |

### Auto-hébergement

Le plan cite MinIO. Il n'est plus une option : ses images ont été retirées
des registres publics en octobre 2025 et son dépôt est archivé depuis avril
2026, donc sans correctif de sécurité. Un stockage auto-hébergé reste
possible avec un autre logiciel, par exemple SeaweedFS, utilisé pour la
recette. Il ajoute l'exploitation, la sauvegarde et la haute disponibilité
du stockage à la charge de l'équipe : à ne retenir que si une contrainte
l'impose.

## Recommandation

**Un fournisseur européen managé**, Scaleway ou OVHcloud, en région
française :

- données personnelles stockées en France par une société de droit
  français ;
- versionnement, cycle de vie et verrouillage disponibles pour la décision
  US-073 ;
- coût de sortie faible ou nul, donc réversibilité peu coûteuse ;
- aucune charge d'exploitation du stockage.

Le choix entre les deux se fait sur devis et selon les autres services déjà
souscrits par l'acquéreur. Cette recommandation est technique : elle ne
remplace pas l'avis du délégué à la protection des données ni l'examen
contractuel.

## À vérifier avant de signer

- tarif OVHcloud et tarifs des trois autres, par devis ;
- niveau de certification exigé par l'acquéreur : HDS, SecNumCloud ;
- accord de sous-traitance au sens du RGPD ;
- chiffrement au repos par défaut du bucket ;
- test du bucket réel avec `php bin/console app:storage:check`.

## Décision

- Fournisseur retenu : ☐ Scaleway ☐ OVHcloud ☐ Amazon S3 ☐ Cloudflare R2 ☐ autre :
- Région :
- Nom et fonction :
- Date :
