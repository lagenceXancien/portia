# US-032 — Décision : inscription HSTS preload

Décision attendue de l'acquéreur (manager L'Agence X). Préparé le 2026-09-28.

## De quoi il s'agit

Depuis US-031 l'application envoie `Strict-Transport-Security:
max-age=31536000; includeSubDomains` sur toute réponse HTTPS. Le navigateur
qui l'a reçu une fois refuse ensuite tout accès HTTP au domaine pendant un an.
Le **preload** va plus loin : le domaine est inscrit dans une liste embarquée
par Chrome, Firefox, Safari et Edge, et le HTTPS est imposé avant même la
première visite.

## Pourquoi c'est quasi irréversible

- La sortie de la liste prend plusieurs mois et n'atteint que les navigateurs
  mis à jour.
- La directive `preload` exige `includeSubDomains` : **tous** les
  sous-domaines de `avatawork.com`, présents et futurs, devront servir du
  HTTPS valide, y compris les outils internes, les environnements de test et
  les services tiers hébergés en sous-domaine.
- Une seule erreur de certificat rend le service inaccessible sans message
  de contournement possible.

## Préconditions avant un « oui »

1. Domaine transféré à l'acquéreur et sous son contrôle (US-168).
2. Inventaire complet des sous-domaines, chacun en HTTPS valide.
3. Renouvellement automatique des certificats en place et surveillé.
4. HSTS sans preload en production depuis au moins un mois sans incident.

## Options

| Option | Effet | Recommandation |
| --- | --- | --- |
| Non | HSTS classique reste actif (déjà livré) | — |
| Plus tard | réexaminer après le transfert du domaine et un mois de production | **Recommandée** |
| Oui | ajouter `; preload` et soumettre sur hstspreload.org | seulement une fois les préconditions remplies |

## Décision

- Décision : ☐ Non ☐ Plus tard ☐ Oui
- Nom et fonction :
- Date :
- Si « Oui » : date de soumission sur hstspreload.org et responsable du suivi.
