# Économie, crédits et plafonds

Les comportements proposés sont `[HYPOTHÈSE]` de conception. Les limites constatées sont L03/L06/L07/L12. Aucun prix, marge, budget, latence ou volume n'est inventé.

## Deux limites distinctes

1. **Plafond client** : maximum de crédits que l'entreprise a autorisé pour la tâche. Il est garanti par la transaction Billing, même si un fournisseur facture davantage. L'excédent est un coût Avatawork, sauf nouvelle autorisation obtenue avant des travaux supplémentaires.
2. **Plafond d'exposition Avatawork** : maximum de coût fournisseur/outil/infrastructure acceptable avant arrêt. L'observation tardive d'un compteur et une annulation ne prouvent pas une borne dure. La version examinée n'expose pas de champ monétaire direct dans `TurnStartParams` ; U03 reste bloquante jusqu'à preuve.

Ne pas afficher « plafond garanti de dépense OpenAI » si seul le plafond client est garanti. Le mécanisme d'admission limite les nouvelles tâches ; il ne bloque pas à lui seul les appels internes déjà engagés par le moteur.

## Réutilisation du ledger

Réutiliser `CreditReservationService` pour l'admission atomique et la régularisation, mais ajouter un chemin AgentWork explicite : propriétaire de réservation, budget total, segments consommés, montant encore réservé, durée/lease et statut de rapprochement. `settle(actual)` peut dépasser l'estimation actuellement ; ne pas réutiliser ce comportement comme garantie de plafond (L06).

Réserver l'enveloppe autorisée puis suivre consommation acquise et réserve restante sans recréer le solde du workspace. Une attente humaine peut libérer seulement la portion démontrée non engagée ; une reprise exige une nouvelle admission atomique. Les opérations en vol restent en rapprochement. Les expirations ne doivent pas être transformées en facture réelle sur la base d'une estimation sans règle commerciale explicite.

La release devra couvrir les replays du cron, settlement concurrent, retry de callback, annulation, plafond journalier/mensuel et réinitialisation de période. Aucune double comptabilisation du coût d'un outil déjà débité par son service métier.

## Mesure de consommation

La preuve locale contient les catégories de tokens, mais pas leur sémantique de facturation complète. Qualification nécessaire pour déterminer les inclusions : entrée cachée incluse dans entrée totale, raisonnement inclus ou non dans sortie, cache write, compaction, répétitions, sous-tâches et tiers de service. Ne pas additionner tous les champs par défaut.

Chaque relevé est conservé avec tentative/session/tour, compteur d'origine, modèle et tier effectifs, identifiant local de mesure, date, schéma et tarif. Si compteur cumulatif : facturer le delta depuis la dernière mesure acquittée ; si une nouvelle tentative repart à zéro : changer de partition. Si l'usage final manque : `pending_usage`, jamais zéro implicite. Un événement répété ne produit pas une seconde écriture.

Comparer échantillons réels et relevés fournisseur accessibles au compte. Vérifier leur granularité : un total organisation ne permet pas nécessairement d'attribuer chaque coût à une tâche. `account/usage/read` n'est pas la solution API-only (E03). L'accès et la capacité de rapprochement exact des autres relevés doivent être qualifiés, pas supposés.

## Modèle de coût à renseigner

Variables : `T_in_uncached`, `T_in_cached`, `T_out_billable`, éventuelle catégorie de cache write séparée, prix par million `P_*`, coûts d'outils `C_tools`, exécution `C_runtime`, stockage `C_storage`.

```text
C_model = (T_in_uncached × P_in + T_in_cached × P_cached
           + T_out_billable × P_out + catégories supplémentaires non chevauchantes) / 1 000 000
C_task = C_model + C_tools + C_runtime + C_storage
credits_calculés = conversion_décimale(C_task, grille_tarifaire_versionnée)
credits_client = min(credits_calculés_éligibles, plafond_autorisé)
coût_absorbé = coût_non_récupéré_selon_grille
coût_par_livrable_accepté = coût_total_période / livrables_acceptés_période
```

Ne pas confondre devise fournisseur, devise commerciale et unité de crédit. Conversion, arrondi et marge sont des décisions Finance/Produit. Refuser une opération dont le prix applicable est absent ; le fallback zéro de `CostCalculator` est inadapté à ce contrat.

## Bornage fournisseur à démontrer

Étudier dans l'ordre : limites de sortie réellement supportées et contrôlables ; limitation du nombre d'étapes ; limites sur outils ; maximum de durée ; arrêt des processus ; enveloppes au niveau projet/clé si elles sont véritablement bloquantes. Les paramètres ne sont retenus qu'après documentation et test sur le runtime qualifié. Ne pas confondre alerte budgétaire fournisseur et arrêt dur.

Si le moteur n'offre pas une borne totale calculable, quantifier l'exposition résiduelle à l'arrêt sous concurrence et panne, fixer une réserve Avatawork et obtenir la décision financière. Si cette exposition reste sans borne acceptable, la capacité n'est pas prête à être vendue ; choisir une exécution plus bornée ou réexaminer le moteur. Aucun proxy de facturation improvisé ne doit être introduit sans contrat fournisseur qualifié.

## TCO

Le fichier [cost-model.json](cost-model.json) conserve les entrées inconnues à `null`. Scénarios bas/base/haut fondés sur entreprises actives, tâches, longueurs, outils et concurrence réels ; aucun ±20 % arbitraire. Ajouter construction, QA, exploitation, support, incidents, export et sortie fournisseur. Totaux 3/5 ans à calculer quand volumes et prix datés seront disponibles ; cette absence n'empêche pas le découpage technique.
