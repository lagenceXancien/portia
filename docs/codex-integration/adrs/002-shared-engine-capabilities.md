# ADR 002 — Moteur commun et capacités métier configurables

Date : 8 septembre 2026. Statut : orientation produit acceptée par le demandeur ; conception détaillée proposée, qualification à réaliser. Complète ADR 001 sans lever les restrictions fournisseur.

## Décision

Avatawork réutilise un moteur Codex commun. Brain, Flow, Revenue, Social et les autres noms AX désignent des capacités et parcours métier ; ils n'impliquent ni agents autonomes ni services distincts. Une tâche peut employer plusieurs compétences et outils. Il n'existe pas de routeur obligatoire entre agents métiers.

Commun signifie même logiciel et contrats réutilisés, pas un processus, compte utilisateur, contexte ou répertoire partagé entre tâches. Chaque exécution conserve les frontières d'isolation de l'architecture. Les politiques restent vérifiées à chaque opération.

L'Agence X est un workspace client ordinaire : aucune permission spéciale inscrite dans le code commun. Ses méthodes peuvent être privées. Microsoft est un fournisseur configurable, pas une condition d'existence du SaaS. L'autorité des données et workflows existants est auditée avant de reconstruire une fonction.

## Répartition du travail

| Nature | Exemples | Mode de livraison |
|---|---|---|
| Socle partagé | Tâches, exécution, budgets, droits, journal, approbations, documents, catalogue | Développé et qualifié une fois, exploité pour tous les workspaces |
| Configuration métier | Consignes, templates, formulaires supportés, choix d'outils et de validateurs, seuils admis | Version publiée par un administrateur autorisé dans les limites imposées par le socle |
| Extension logicielle | Nouveau calcul de marge, adaptateur comptable, nouveau type de transition | Développement, revue, tests et déploiement ; un skill ne crée pas ces garanties |

Ne pas construire un langage universel de workflow ou un éditeur no-code complet pour anticiper tous les métiers. Commencer par des contrats typés et les besoins démontrés ; n'ajouter un mécanisme générique que lorsqu'il réduit une duplication réelle.

## Contrat d'une capacité proposée

Une capacité possède identifiant stable, version immuable, propriétaire, description, schémas d'entrée/sortie, versions de skills/templates, références d'outils requis et facultatifs, ressources autorisées, politique d'approbation compatible, limites économiques, références de tests et état de publication. Aucun secret ni historique client dans un package.

Cycle : brouillon → qualifiée → publiée → retirée. Publication contrôlée ; une modification crée une nouvelle version. Les fichiers de skill et scripts ne sont pas modifiables librement dans un runtime en production. Les paramètres d'entreprise sont validés par schéma et ne peuvent pas élargir les droits de plateforme.

À l'admission, Avatawork résout les versions et dépendances en un manifeste d'exécution. L'intersection des droits utilisateur, du workspace, du projet/mandat, de l'offre, des connexions et de la politique plateforme détermine les outils. Une dépendance obligatoire absente bloque le démarrage avec une raison compréhensible. Une dépendance facultative absente ne permet qu'un mode dégradé explicitement défini et visible.

Les versions assurent la traçabilité ; elles ne figent pas un droit révoqué. Une tâche en attente doit vérifier les permissions, la disponibilité et les interdictions de sécurité avant reprise. Une compétence retirée pour danger bloque les prochaines utilisations, y compris une reprise concernée. Le rollback ne réactive jamais silencieusement cette version.

L'IA peut sélectionner une compétence parmi les capacités admises. Elle ne peut ni publier une capacité, ni installer une dépendance, ni accorder un droit. Un routage incertain déclenche une clarification ou un refus explicite, jamais une action de portée plus large.

## État et responsabilités

Le cycle d'une tâche IA reste séparé de celui d'un projet métier : une réponse terminée ne signifie pas devis approuvé ou projet livré. Une seule autorité fait foi pour chaque statut, montant, document et validation ; réutiliser le service existant ou développer la fonction manquante. Temporal orchestre les exécutions durables, pas les décisions du modèle.

Une approbation technique Codex et une validation métier ne sont pas équivalentes. La seconde lie décideur, opération, cible, paramètres, version et expiration ; elle est contrôlée à l'exécution. L'outil de calcul fournit les chiffres faisant foi ; le modèle les explique.

## Agent séparé : exception

Exiger une justification écrite : besoin d'isolation distincte, cycle de vie indépendant, parallélisme utile ou amélioration mesurée de qualité. Documenter coût, état, droits, reprise, observabilité et comparaison à une tâche mono-moteur. Aucune orchestration multi-agent automatique dans la release actuelle ; toute extension nécessite une nouvelle décision et des capacités fournisseur qualifiées.

## Conséquences

Moins de duplication d'orchestration et de connecteurs ; parcours transverses plus simples. En contrepartie, régressions du socle potentiellement communes, catalogue à gouverner, compatibilité des capacités à maintenir et effets externes toujours à tester. Pas de promesse d'architecture couvrant universellement tous les besoins.

Le changement porte sur le plan. Il ne livre pas les modules AX, ne migre pas Claude et ne démontre pas le support production App Server.
