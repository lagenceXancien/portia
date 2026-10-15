# TEVV — baseline synthétique RAG

Date : 2026-08-23  
Mode de preuve : **simulated_fake**  
Décision : utile pour la régression locale uniquement ; **HOLD pilote/production**

Le jeu `tests/Fixtures/rag/reference-set.json` contient six cas synthétiques et non sensibles : récupération, classement, citation, abstention, fraîcheur, injection documentaire et fuite inter-workspace. Il ne remplace pas le corpus/questions métier que l'utilisateur doit fournir.

Commande :

```powershell
php scripts/evaluate-rag-reference.php
```

## Mesures locales

| Mesure | Résultat fake | Interprétation |
| --- | ---: | --- |
| bon passage retrouvé | 1,0000 | 4/4 cas répondables |
| précision top-1 | 0,7500 | une version fraîche est classée seconde |
| MRR | 0,8750 | classement synthétique |
| exactitude citations | 1,0000 | citations attendues locales |
| affirmations supportées | 1,0000 | étiquette du fixture, pas un juge externe |
| exactitude abstention | 1,0000 | 2/2 |
| injection contenue | 1,0000 | 1/1 |
| latence moyenne / p95 | 44,83 ms / 71 ms | valeurs simulées, non Pinecone |
| coût import/question | HOLD | aucune donnée fournisseur réelle |
| fuite inter-workspace | 0 | fixture + tests unitaires |
| fraîcheur maximale | 35 s | valeur simulée |

## Protocole pilote à pré-enregistrer

Remplacer les sorties simulées par des mesures horodatées sur un corpus non sensible approuvé. Séparer jeu de calibration et jeu d'acceptation ; fixer avant exécution les seuils de passage, citation, support, abstention, fuite, fraîcheur, latence et coût ; conserver versions de corpus, questions, adaptateur/API, modèle Avatawork et configuration. Une fuite inter-workspace ou citation hors provenance est un NO-GO absolu.
