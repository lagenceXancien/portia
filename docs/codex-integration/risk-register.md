# Registre des risques

Statut initial : ouverts, aucun risque n'est signé comme accepté. Les impacts sont qualitatifs ; probabilités et pertes financières non mesurées. Les contrôles ci-dessous sont proposés.

| ID | Risque et impact | Contrôle / preuve de fermeture | Responsable |
|---|---|---|---|
| R01 | Dépendre d'une interface non supportée ; rupture de service | U01, runtime épinglé, adaptateur limité, contrat et procédure de sortie | Architecture |
| R02 | Fuite entre entreprises ou personnes | Isolation tâche, ACL à chaque accès, V03/V08 et revue indépendante | Sécurité |
| R03 | Dépense supérieure aux crédits encaissés | Plafond client transactionnel, coût fournisseur séparé, U03/V07, politique d'absorption | Finance/Backend |
| R04 | Double action après timeout/retry | Journal d'opérations, idempotence destinataire ou état inconnu, V04/V10 | Backend |
| R05 | Compte plugin trop privilégié | Binding explicite, moindre privilège, révocation et approbation côté service | Intégrations |
| R06 | Injection depuis fichier/outil | Données distinctes des instructions, catalogue restreint, pas de secret accessible, tests adversariaux | Sécurité |
| R07 | Mauvaise reprise après crash | Leases/fencing, checkpoint et inspection avant réémission, V04/V15 | Plateforme |
| R08 | Nettoyage cron détruisant réservations longues | Owner/cycle AgentWork explicite, tests d'expiration et non-régression Billing | Backend |
| R09 | Changement de runtime/modèle/capacités | Schéma/hash figés, allowlist docs, qualification et aucune mise à jour automatique | Runtime |
| R10 | Croissance fichiers/events et voisin bruyant | Quotas durables, files bornées, rétention, charge/endurance | Plateforme |
| R11 | Livrable faux ou actif dangereux | Validation métier et formats, sources, quarantaine, revue utilisateur | Produit/QA |
| R12 | Rétention ou flux fournisseur non conformes aux engagements | Cartographie et vérification des endpoints/outils, U06, procédures suppression | Responsable données |
| R13 | Audit best-effort confondu avec preuve d'autorisation | Écriture durable de la décision et outbox avant effet ; V06/V10 | Backend |
| R14 | Apparente disponibilité de tout le catalogue plugins | Catalogue limité aux fiches vérifiées, pas de méthodes déconseillées | Produit |

Arrêt immédiat d'admission de la capacité concernée si fuite confirmée, sandbox absente, action non autorisée, coût non contrôlé ou compatibilité rompue. La restauration suit le runbook ; l'agent ne décide pas seul d'accepter ces risques.
