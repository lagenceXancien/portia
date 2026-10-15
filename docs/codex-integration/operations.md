# Exploitation, livraison et sortie

Spécification proposée `[HYPOTHÈSE]`. Aucun hébergement ni SLO n'est déclaré opérationnel par ce document.

## Déploiement

- Images runner/runtime verrouillées par version et empreinte ; schéma conservé avec chaque image. Aucun téléchargement de dernière version au démarrage.
- Workers dédiés, isolation et réseau qualifiés, stockage privé sauvegardé, observabilité indépendante de PHP-FPM. Environnements dev/qualification/production séparés.
- Configuration en couches administrées ; utilisateurs et modèles ne peuvent pas modifier runtime, providers, réseau, coffre ou paramètres expérimentaux.
- Secrets injectés par référence ; renouvellement sans inclusion dans prompts, logs, historiques de sessions ou archives. Révoquer l'ancienne clé après contrôle du nouveau chemin ; prévoir drainage.
- Migrations additives avant application ; compatibilité de lecture de l'ancienne release pendant rollback. Pas de destruction du ledger et des preuves d'action.
- Activer par feature flag uniquement après les gates ; un flag ne remplace pas l'autorisation serveur.

## Observabilité

Identifiants opaques : task/attempt/command/operation/workspace pseudonymisé dans logs techniques. Traces brutes sensibles séparées des logs d'exploitation, chiffrées et soumises à rétention/ACL ; aucune chaîne de pensée rendue comme justification produit.

Mesures : longueur/âge de file, durée par état, attente humaine, concurrence, workers expirés, RPC inconnus, erreurs parsing, pertes de lease, consommation connue/inconnue, crédits réservés, coût absorbé, actions en rapprochement, refus d'accès, artefacts rejetés, échec d'audit/outbox, croissance stockage. Alertes avec seuils approuvés ; pas de chiffres de disponibilité fictifs.

Healthcheck runner : processus supervisé, version attendue, filesystem/coffre accessibles et protocole sain. Le healthcheck ne lance pas une génération facturable. Une panne OpenAI dégrade l'admission ; les tâches existantes et résultats restent consultables.

## Runbooks obligatoires

| Incident | Réponse et preuve de clôture |
|---|---|
| Fournisseur indisponible/quota | Bloquer nouvelles admissions concernées, maintenir résultats, retries bornés uniquement si pas d'effet inconnu ; reprise après contrôle |
| Usage ou coût anormal | Kill switch modèle/entreprise/global, arrêt d'admission, interruption, rapprochement ; aucune remise à zéro des compteurs |
| Worker perdu | Fencing de l'ancien worker, état inconnu/reconciling, inspection des opérations et traces avant nouvelle tentative |
| Action externe ambiguë | Interroger le destinataire par référence, ne pas réémettre ; intervention opérateur si aucune preuve récupérable |
| Connexion révoquée | Invalider bindings/tokens, arrêter accès, demander reconnexion ; ne pas essayer une autre identité silencieusement |
| Secret compromis | Révocation et rotation, arrêt des allocations concernées, audit de portée, traitement selon politique incident |
| Sandbox non effective | Refus de démarrage et retrait de la capacité ; aucun repli Full Access |
| Échec journal d'action | Refuser nouvelle écriture sensible si sa preuve durable n'a pas été enregistrée |
| Sortie dangereuse/invalide | Quarantaine et message utile ; jamais publication automatique |
| Rupture version Codex | Désactiver l'adaptateur incompatible, drainer, revenir à l'image qualifiée ; préserver les sessions non migrables |

## Sauvegarde et restauration

Sauvegarder états métier, ledger, décisions, manifestes d'artefacts et bundles de sessions nécessaires ; exclure credentials. Assurer cohérence par marqueurs de checkpoint et numéro de tentative. Conserver séparément données transactionnelles et journaux de progression à rétention plus courte.

Exercer une restauration sur une autre allocation/version compatible ; vérifier droits, non-duplication et coût. RTO/RPO sont U05. Ne pas promettre portabilité intégrale d'un état Codex entre versions : si incompatible, préserver l'ancien runtime isolé pour extraction ou terminer avec un résultat partiel documenté.

## Arrêt et rollback

1. Désactiver admissions nouvelles de la version concernée.
2. Drainer les tâches saines ; interrompre les tâches dangereuses et bloquer actions externes.
3. Conserver IDs et états inconnus ; rapprocher coûts et effets.
4. Restaurer l'image et configuration précédentes compatibles ; ne pas downgrader destructivement la base.
5. Réexécuter les contrôles minimaux de santé/ACL/billing ; réactiver après décision du responsable.

Le rollback technique ne peut pas annuler un effet externe irréversible. Seules les compensations explicitement supportées sont exécutées, avec leurs propres droits et preuves.

## Rétention et suppression

Définir des politiques distinctes pour contenu client, contexte matérialisé, sessions Codex, journaux d'usage, audit, données chez OpenAI et services tiers (E10). Les durées sont à fixer avec le responsable des données. Suppression locale ≠ suppression des copies déjà envoyées. La procédure doit couvrir exports, sauvegardes et obligations de conservation comptable ; aucune conclusion juridique définitive dans ce dossier.

## Sortie fournisseur

Exporter le contrat métier Avatawork, sources, décisions, fichiers et détails de facturation dans des formats indépendants. L'adaptateur Codex est remplaçable ; les états internes Codex ne sont pas déclarés portables. Une migration de moteur exige nouvelle qualification, pas un changement de variable d'environnement. Le coût de sortie est une entrée du modèle économique.
