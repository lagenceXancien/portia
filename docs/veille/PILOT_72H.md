# Pilote staging 72 heures - Agent IA de veille

Le pilote commence apres les smokes C14, sur un feature flag limite. Il dure au
moins 72 heures completes et couvre au minimum 20 veilles autorisees.

## Echantillon minimal

| Groupe | Nombre | Contenu attendu |
|---|---:|---|
| URL officielle stable | 3 | peu ou pas de changement |
| URL officielle evolutive | 3 | changement verifiable |
| URL media/publication | 3 | bruit et mises a jour frequentes |
| Sujet Serper | 4 | decouverte multi-domaines |
| Hybride | 4 | URLs imposees + decouverte sans doublon |
| Erreur controlee | 2 | 404, timeout ou fournisseur substituable |
| Critique source primaire | 1 | voie urgente officielle |

Chaque veille a un proprietaire, un Work Folder, une frequence, une classe de
cout et un resultat attendu. Les sujets ne doivent contenir aucune donnee
personnelle ou secret. Deux comptes issus de workspaces differents servent au
test negatif d'isolation.

## Deroulement

1. Noter `PILOT_STARTED_AT` en UTC, commit, schema et 20 identifiants dans le
   ticket prive de staging.
2. Activer le flag uniquement sur le perimetre pilote.
3. Verifier a H+1 les workers, runs, erreurs, couts, emails et objets S3.
4. Verifier a H+24 et H+48 : taux de runs partiels, file de revue, doublons,
   digests 08 h/fuseau et consommation par fournisseur.
5. A H+72 ou plus, generer le rapport final :

   ```bash
   php ops/staging/watch-pilot-report.php \
     --started-at=2026-07-22T18:00:00Z \
     --expected-watches=20 \
     --output=/var/lib/avatawork/reports/watch-pilot.json \
     --final
   ```

Le rapport n'extrait ni affirmation, ni URL, ni preuve, ni email. Il contient
uniquement volumes, statuts, latence critique, couts, anomalies et portes de
sortie.

## Portes automatisees

- duree au moins 72 h et au moins 20 veilles ayant reellement execute ;
- p95 entre debut du run et livraison d'une alerte critique inferieur a 300 s ;
- aucune cle semantique d'alerte dupliquee ;
- aucun signal `immediate` sans alerte ;
- tout critique insuffisamment corrobore reste `review` ;
- aucune livraison d'alerte en echec au rapport final ;
- worker sain au moment de la cloture.

Si aucune alerte critique n'a ete observee, la porte de latence reste non
conforme : lancer le scenario critique officiel autorise, sans fabriquer de
contenu trompeur dans une source publique.

## Revue humaine obligatoire

- Les 20 veilles couvrent bien URL, sujet, hybride, stable, evolutif et panne.
- Chaque alerte et digest a une preuve accessible au bon workspace uniquement.
- Les emails arrivent dans les boites de test, une fois par canal.
- Les faux positifs et non pertinents peuvent etre marques et reapparaissent
  dans les statistiques sans modifier la preuve.
- Les couts Firecrawl, Serper et IA sont acceptables pour le plan pilote.
- Aucun secret, contenu brut, prompt, URL privee ou donnee personnelle
  n'apparait dans journald, OpenTelemetry ou Langfuse.
- La restauration du dump et le rollback applicatif ont une preuve horodatee.

## Gestion des ecarts

Un ecart critique (isolation, SSRF, secret, perte, double notification) arrete
le pilote, desactive le flag et declenche le rollback. Un ecart majeur corrige
reinitialise la fenetre de 72 h pour le code corrige. Un incident fournisseur
externe documente peut etre exclu de la mesure de disponibilite, mais jamais
des couts ni du compte des runs partiels.

## Dossier final C15

Le dossier contient le commit, les checksums de sauvegarde, le rapport JSON,
les preuves de smoke et rollback, la matrice des 20 veilles anonymisee, les
couts, les anomalies/corrections, les versions de prompts et le statut final du
feature flag. C15 ne vaut pas autorisation de production.
