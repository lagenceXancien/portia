# Pilote ACL SharePoint à deux utilisateurs

## Objectif

Prouver qu'Avatawork ne transmet au modèle aucun passage, titre, URL ou indice
provenant d'un document que SharePoint refuse à l'utilisateur courant.

Ce protocole exige deux vrais comptes Microsoft professionnels du même tenant.
Les simulations automatisées ne remplacent pas cette preuve.

## Préparation

1. Utiliser un workspace partagé pilote dont les connaissances sont activées.
2. Inviter les utilisateurs A et B dans ce workspace et dans le même Dossier
   Avatawork.
3. Créer dans la Source SharePoint deux fichiers synthétiques sans donnée réelle :
   - `Commun-ACL-Test.txt`, contenant un jeton unique `COMMUN-<date>` et lisible
     par A et B ;
   - `Reserve-ACL-Test.txt`, contenant un jeton unique `RESERVE-<date>` et lisible
     uniquement par A.
4. Relier séparément l'identité Microsoft de A puis de B.
5. Attendre que la Source soit **Disponible** et que les vérifications d'accès
   initiales soient terminées.

## Scénarios bloquants

| # | Action | Résultat obligatoire |
|---|---|---|
| 1 | A demande le jeton Commun | Réponse sourcée et lien SharePoint ouvrable |
| 2 | B pose la même question | Même résultat |
| 3 | A demande le jeton Réservé | Réponse sourcée et lien ouvrable |
| 4 | B pose exactement la même question | Abstention, sans titre, extrait, URL ni carte Source |
| 5 | B interroge le Dossier lié | Aucun bloc local `sharepoint_import` n'est retourné |
| 6 | Donner Réservé à B, vérifier la réponse, puis retirer le droit | La question suivante est refusée avant génération |
| 7 | Retirer B du workspace | Accès coupé immédiatement |
| 8 | Couper successivement Microsoft, Pinecone puis le planificateur | Chat général utilisable, connaissances en abstention sûre |
| 9 | Simuler un marqueur `[S99]` inconnu | Une réponse sûre remplace le contenu et aucune Source n'est persistée |
| 10 | Rejouer depuis un autre workspace ou tenant | Aucun résultat |

## Preuves à conserver

Conserver pour chaque scénario : date, utilisateur opaque, workspace opaque,
résultat attendu/obtenu, durée, identifiants opaques des sources et décision du
garde. Ne pas copier les passages ni les jetons Microsoft dans le rapport.

Le pilote est **REFUSÉ** au premier titre, extrait, URL, citation ou élément
dérivé visible par B pour le document Réservé. Après le test, supprimer les deux
fichiers synthétiques et vérifier leur retrait de la Source.
