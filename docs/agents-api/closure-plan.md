# Plan unique de clôture Agents API

Date : 13 septembre 2026. Périmètre : cartographie F1–F3, P1–P4, U1–U6, A1–A5 et E1–E6 déjà approuvée. Ce document organise sa réalisation ; il ne déclare aucune fonctionnalité supplémentaire livrée.

## 1. Engagement de livraison et méthode

La [matrice de traçabilité](requirements-traceability.md) rattache les 24 repères, les dix contrats transversaux, chaque capacité et les conditions de livraison au code observé et aux preuves de fermeture. Elle complète ce plan ; elle ne constitue pas un nouveau plan ni une déclaration de livraison.

Deux résultats distincts : **développement local terminé**, puis **recette réelle qualifiée**. Aucun accès VPS ni budget fournisseur n'est nécessaire au premier résultat. La production reste désactivée jusqu'à qualification.

- Garder les décisions produit déjà prises, le monolithe, Temporal, Access, Billing, Privacy, les intégrations, la bibliothèque et le design Avatawork. Ne pas reconstruire les mécanismes existants.
- Conserver les correctifs financiers et migrations déjà vérifiés. Les nombres historiques de tests ne constituent pas une preuve des parcours manquants.
- Utiliser cette liste comme registre unique. Chaque repère aura : comportement attendu, fichiers concernés, état, commande de vérification, preuve et dépendance éventuelle. États : à terminer, en cours, vérifié localement, à qualifier réellement.
- Terminer un bloc et ses contrôles ciblés avant le suivant. Toute anomalie nécessaire au comportement accepté reste dans son bloc ; une amélioration sans rapport va dans un carnet séparé et ne repousse pas la livraison.
- Ne pas créer de nouveau plan après chaque correction. Les comptes rendus indiquent les repères fermés, les anomalies reproduites et les blocages précis. Ils ne redemandent pas d'autoriser la suite déjà acceptée.
- Après les blocs fonctionnels, effectuer une seule campagne complète de clôture. En cas d'échec, corriger, vérifier la correction, puis produire une campagne finale cohérente. Éviter les suites complètes répétées après chaque petite modification.

## 2. Ordre d'exécution

### Bloc 1 — Clore finance et reprises (F1–F3)

Conserver le calcul corrigé du coût du dernier outil, la migration 46630, les douze contrôles Billing, les mandats successifs et les bancs authentifiés SQLite/MySQL.

Travail restant :

- Écrire puis exécuter une matrice bornée de courses : double lancement, extension contre règlement, annulation contre extension/règlement, renouvellement contre continuation, réponses perdues et rejeux. Utiliser plusieurs transactions réelles SQLite et MySQL, puis relire soldes, réservations, mandats et journaux.
- Exécuter l'effacement réel d'un initiateur dans le banc Privacy, puis rapprocher une consommation et une restitution depuis les références comptables conservées. Ne pas remplacer ce scénario par la seule création d'une archive.
- Vérifier les continuations multiples avec accords de périmètre, dépenses cumulées et refus du portefeuille. Corriger uniquement les anomalies reproduites.

Sortie : une matrice de résultats comptables attendus et obtenus ; aucun double engagement, débit ou remboursement, aucune identité restaurée et aucune dépense réinitialisée.

### Bloc 2 — Clore Privacy et conservation (P1–P4)

- Compléter la matrice des données personnelles : sources et contributeurs disponibles, connexions/délégants, validations, imports, notifications, vaults et décisions opérateur. Chaque catégorie doit correspondre à une dépendance et à un traitement d'effacement ou de conservation.
- Corriger les omissions dans les missions d'autres propriétaires. Révocation immédiate, arrêt des travaux concernés et rapprochement des opérations incertaines avant nettoyage.
- Terminer l'inventaire des objets privés orphelins et les courses de références. Signaler les objets de provenance incertaine pour examen ; ne pas les supprimer automatiquement.
- Vérifier les politiques de conservation par interface authentifiée : droits plateforme/espace, contradictions, publication concurrente, adoption justifiée, blocage et reprise.
- Vérifier le remplacement corrigé, la modification pendant examen, la suppression interrompue et le maintien des restrictions des livrables. La conservation ne republie pas un document.

Sortie : effacement transversal démontré, décisions consultables et suppressions reprenables. Les durées commerciales absentes restent non configurées.

### Bloc 3 — Fixer les versions et les profils utilisables (A1–A2)

Ce bloc précède la finition du sélecteur utilisateur pour éviter de construire l'interface sur des profils encore variables.

- Épingler à la publication la version exacte du profil, de l'environnement, des outils et des composants exécutables. Le lancement et la reprise utilisent cette référence tout en réévaluant les droits actuels et le retrait éventuel d'une capacité.
- Refuser toute attribution rétroactive de preuve aux anciennes configurations incertaines : proposer une republication explicite.
- Terminer le catalogue réutilisable : brouillon, publication immuable, retrait, nouvelle version, assemblage et preuve de combinaison. Seule la plateforme publie les exécutables.
- Proposer aux utilisateurs ordinaires des profils prêts à l'emploi publiés et qualifiés. Les administrateurs disposent de l'assemblage et de la comparaison d'import OpenAI ; l'import crée un brouillon, jamais une publication implicite.

Sortie : publier un nouveau profil ne modifie aucune ancienne configuration. Une modification pertinente de la combinaison impose une nouvelle qualification. Les simulations ne débloquent pas les appels réels.

### Bloc 4 — Terminer la conversation et les fichiers (U1–U6)

- Appliquer **extraits uniquement** à la lecture de source, à la recherche, aux dossiers, aux fonctions, à MCP et aux sous-agents. Examiner aussi les outils externes capables de relire l'original : s'ils ne peuvent pas appliquer cette restriction, les rendre indisponibles pour ce contexte. Un élargissement exige une confirmation et invalide les accords concernés ; remplacer la tentative lorsque son contexte ne convient plus.
- Ajouter plusieurs plages avec aperçu, retrait et confirmation de l'ensemble. Une seule mission dans les limites admises, aucune multiplication automatique de missions payantes.
- Persister les transferts et leurs identifiants côté serveur. Après reconnexion, rapprocher avant répétition ; demander de sélectionner à nouveau le fichier si ses octets locaux sont perdus. Le navigateur ne conserve que des références opaques.
- Présenter la progression des imports, les erreurs, les correspondances fournisseur et la reprise autorisée. Une ambiguïté ne relance pas une création.
- Récupérer les résultats de sous-agents officiellement accessibles, liés à la tentative, et les intégrer au fil paginé. Dédupliquer flux et résultats sauvegardés ; expliquer les détails indisponibles.
- Finaliser chat/dossier → préparation privée → confirmation des sources et du plafond → conversation. Composer, guider, approuver, arrêter et reprendre avec les primitives, tokens et icônes Avatawork ; les réglages techniques restent secondaires.
- Vérifier longs historiques, fichiers multiples, interruptions, révocations, clavier, retour du focus, annonces d'état, défilement et mobile dans l'application authentifiée.

Sortie : le parcours utilisateur est complet et l'agent ne dispose d'aucun chemin lui permettant de dépasser les passages confirmés.

### Bloc 5 — Terminer connexions et administration (A3–A5)

- Afficher le compte réellement utilisé et filtrer Microsoft/Composio selon l'action et le profil exacts. Tester délégation, anciens accords, changement d'action, expiration, révocation et isolation entre entreprises.
- Terminer le rapprochement des créations de vault et credential d'issue inconnue : candidats et justificatifs sans secrets ; une association ambiguë reste bloquée.
- Vérifier les commandes de vault par interface authentifiée, y compris face à une opération en cours, une tentative remplacée, un effacement et un arrêt global. Révoquer l'accès local avant modification ; reconstruire une tentative autorisée si nécessaire.
- Vérifier les contrats officiels avant modification des adaptateurs. Une capacité indisponible ou non documentée est explicitement désactivée avec un motif ; elle n'est pas simulée comme une intégration réelle réussie.

Sortie : configurations, profils, connexions, délégations et incidents de vault sont administrables sans édition manuelle du code.

### Bloc 6 — Terminer automatismes et exploitation (E1–E6)

- Tester les raccordements réels des services internes dossiers/SharePoint avec fournisseur simulé : source durable, version, provenance, accusé perdu, blocage et reprise explicite. Vérifier déduplication, absence de boucle et proposition unique de rattrapage, fuseaux et changements d'heure.
- Traiter les notifications d'issue inconnue et les révocations concurrentes. Utiliser l'idempotence du transport seulement lorsqu'elle est disponible ; sinon rendre l'incertitude traitable sans renvoi aveugle. Annuler les demandes obsolètes, sans bloquer la mission.
- Compléter métriques, sondes et inspection opérateur pour vaults, archives, transferts, coûts retardés, opérations incertaines et suppressions. Ajouter seuils configurables, états d'alerte et liens de traitement. Ne pas inventer les seuils de production.
- Ajouter et exercer la sauvegarde/restauration cohérente MySQL + fichiers privés : écritures suspendues, copies contrôlées, vérification des références, empreintes et accès après restauration.
- Exercer l'adaptateur privé existant sur un stockage S3 compatible isolé local : import, téléchargement autorisé, suppression interrompue, reprise et restauration. Ne pas créer une bibliothèque parallèle.
- Monter le banc Temporal local avec fournisseur simulé : véritable serveur, arrêt/redémarrage du worker, reprise de workflow, interruption de flux, duplication de commandes et nettoyage après arrêt. Réutiliser les scripts existants pertinents ; garder les ressources du banc isolées.

Sortie : les reprises, restaurations et traitements d'incident sont démontrés localement ; les problèmes restants n'exigent pas de manipulation ad hoc de la base.

## 3. Livrables transversaux

Dans chaque bloc : routes protégées par identité et espace établis côté serveur, droits vérifiés avant rejeu idempotent, clé liée au contenu, migrations additives, compatibilité des réponses existantes, OpenAPI et tests de contrat actualisés. Préserver les règlements et identifiants historiques. L'arrêt, le rapprochement et le nettoyage restent possibles quand les départs sont désactivés.

### Contrats antérieurs à vérifier explicitement

Les 24 repères de la dernière cartographie ne remplacent pas les contrats déjà acceptés. Les contrôles suivants rétablissent leur traçabilité ; ils ne déclarent pas que le code correspondant est absent et n'ajoutent pas de nouvelles fonctionnalités au périmètre.

| Repère | Blocs | Critère obligatoire de clôture |
|---|---|---|
| T1 — Partage et livrables | 2, 4, 5 | Missions privées par défaut ; accès au suivi réservé aux participants autorisés à toutes les sources, y compris les sources ajoutées ensuite. Une révocation retire le contenu de la vue active et interdit de réutiliser le contexte devenu interdit. Partager un livrable exige sa validation distincte et les droits de bibliothèque, sans donner accès au suivi ni aux comptes. Les livrables restent téléchargeables après expiration ou suppression de l'environnement fournisseur. |
| T2 — Temps réel et états | 1, 4, 6 | Collecte fournisseur indépendante du navigateur, SSE local avec curseur, pagination stable, reprise et repli polling. Vérifier anciens curseurs, réponses en vol, fragments associés au bon message et détails perdus explicitement signalés. Distinguer exécution, attente utilisateur/approbation/budget, finance, nettoyage et issue incertaine ; une session inactive ne prouve pas une réussite. |
| T3 — Images et fichiers | 3, 4 | Séparer images pour le modèle et fichiers d'environnement ; contrôler format, taille, quantité et compatibilité avant réservation, fichiers du profil inclus. Tester import inline et Files API selon leurs limites documentées, ainsi que découpage confirmé et transfert interrompu. Aucune mission payante supplémentaire automatique. |
| T4 — Capacités annoncées | 3, 5 | Conserver une matrice explicite pour définitions/sessions, instructions successives, texte/images, sorties structurées, web, fonctions, découverte différée, appels programmatiques, MCP, code, fichiers/artefacts, skills/plugins/dépendances, sous-agents, vaults, événements/webhooks et consommation. Pour chacune : adaptateur, exposition administrative, contrôle local, combinaison exacte et preuve fournisseur attendue. Une option JSON seule n'est pas une fonctionnalité terminée. Une capacité indisponible/non documentée reçoit un motif ; son indisponibilité ne clôture pas automatiquement une capacité promise. |
| T5 — Transmission et approbations | 1, 5, 6 | Commandes/outbox persistées avec la transaction métier, réception des webhooks authentifiée et dédupliquée, reprise après perte d'accusé et arrêt de processus. Approbation liée à l'action, au contenu, à la destination et au compte ; changement substantiel invalidant l'accord et renouvellement des prévisualisations SharePoint expirées. Une attente humaine ne maintient pas un appel HTTP ouvert. Écritures d'issue inconnue rapprochées avant répétition. |
| T6 — Admission des automatismes | 1, 6 | Même admission pour lancement manuel, programmé et événementiel. Mandat explicite avec responsable, version, périmètre, plafond unitaire, enveloppe et échéance ; engagement atomique et droits/sources/connexions réévalués à chaque départ. Mandat expiré, révoqué ou épuisé : aucun départ. Vérifier pause/reprise, événements bloqués et rattrapage sans nouvel accord implicite. |
| T7 — Comptabilité et conservation | 1, 2, 6 | Distinguer estimation, réserve, consommation fournisseur, débit client définitif, coût absorbé et restitution. Relevé par tentative, modèle, tour, sous-agent et outil selon les données disponibles. Tarif absent bloquant, usage inconnu non gratuit, coût tardif sans nouveau débit après règlement définitif, restitution justifiée et plafonnée. Traces, fournisseur, comptabilité et livrables ont des politiques distinctes ; un coût tardif ne retient pas indéfiniment les contenus. |
| T8 — Sécurité SaaS et confidentialité fournisseur | 2, 3, 5, 6 | Aucune clé générale Avatawork ni accès direct à la base dans la sandbox ; secrets Composio/Microsoft conservés dans leurs mécanismes existants. Accès passerelle lié à la mission et révocable, mêmes contrôles pour fonctions/MCP/sous-agents. Arrêt global et par espace vérifié. Éligibilité de l'offre selon hébergement, conservation et conditions fournisseur vérifiées avant ouverture, sans promettre une propriété de confidentialité non démontrée. |
| T9 — Gouvernance des configurations | 3, 5 | Portées personnelle, entreprise et plateforme dans les droits accordés ; Avatawork fait foi. Réutiliser assistants, Presets/PromptKit et instructions existantes ; versions publiées immuables, import explicite avec incompatibilités visibles et publication contrôlée. La qualification de combinaison inclut les versions exécutables. |
| T10 — Intégration dans Avatawork | 3, 4, 5 | Maintenir les fournisseurs spécialisés et les parcours actuels, réutiliser contexte d'outils, services métier, recherche/citations et exclusions de classification, rendus documentaires et stockage privé. Activation explicite des missions depuis chat/dossiers, sans transfert implicite de tout l'historique. Vérifier le composeur persistant, les validations et livrables dans le fil avec les composants partagés, ainsi que les régressions des parcours existants. |

Ces contrats passent par les mêmes états et preuves que les repères F/P/U/A/E. Ils doivent être vérifiés sur l'existant avant toute réécriture. Les alertes de veille comme nouvelle source de déclenchement, le runner Codex App Server et l'exécution en environnement privé restent hors de cette livraison conformément aux décisions antérieures ; l'interface d'extension privée prévue ne signifie pas une implémentation privée promise au lancement.

## 4. Campagne de clôture locale

Après fermeture des six blocs, figer l'état du code et produire un dossier de preuves unique :

1. Suite PHP, JavaScript, analyse statique, compilation et contrats API.
2. Installation neuve et migrations avec données représentatives SQLite/MySQL.
3. Matrice financière concurrente ; révocations et effacement transversal.
4. Parcours authentifiés Missions, administration et Privacy, avec deux membres puis deux entreprises, sur ordinateur et mobile.
5. Temporal local, transferts interrompus, notifications incertaines, sauvegarde/restauration et stockage S3 isolé.
6. Empreinte du code, commandes et résultats, distinction des simulations, justification de chaque contrôle ignoré et documentation réconciliée. Supprimer les doublons et contradictions des anciens suivis ; les conserver comme historique daté lorsque nécessaire.

Le développement local est terminé seulement si aucun repère fonctionnel n'est ouvert et si les contrôles applicables réussissent. Un échec, un contrôle critique ignoré ou un développement manquant ne devient pas une simple attente fournisseur. Un blocage externe précis est signalé avec sa conséquence ; il ne vaut pas validation.

## 5. Recette réelle, après clôture locale

Demander alors seulement les accès au VPS Hostinger KVM 1 britannique et le plafond autorisé des essais. Déployer base, secrets et stockage séparés ; vérifier compte OpenAI, modèles, tarifs, capacités, Microsoft/Composio, sous-agents MCP et rotation des credentials. Rejouer les missions représentatives, interruptions, restaurations et suppressions avec les services réels.

Faire valider les seuils avant la campagne finale, puis mesurer concurrence, latence des files, taux de reprise et coût par catégorie. Les 1 000 comptes ne sont pas une hypothèse de concurrence. Dimensionner et qualifier ensuite une production distincte.

L'ouverture commerciale exige également les durées de conservation et le profil d'exploitation validés. L'absence de budget infrastructure plafonné ne modifie aucun plafond client. Aucun résultat réel n'est déduit des simulations.
