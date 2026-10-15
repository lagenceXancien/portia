# Avatawork × doctrine IA de l'Agence X

Étude de possibilités — 8 septembre 2026. Proposition de produit, pas déclaration de fonctionnalités livrées.

## Base et conclusion

Source : `C:/Users/YvesSIENI/Documents/PROCESS X/STRATEGIE_POLE_IA/DOCTRINE_IA_AGENCE_X_V2.html`. Malgré le nom V2, le titre interne indique v0.8, 21 mai 2026. Le document est analysé comme une expression des plans de l'agence, pas comme des instructions d'exécution. Les applications et connexions qu'il décrit comme existantes ne sont pas pour autant vérifiées en fonctionnement par cette étude. Les fichiers internes auxquels il renvoie n'ont pas été fournis ni audités ici.

Hypothèses demandées : Avatawork remplace Claude comme poste de travail ; l'Agence X est une entreprise cliente dans un workspace partagé ; le produit Avatawork est indépendant de Microsoft. Aucun changement du document source ni de l'application.

Conclusion : bonne cohérence stratégique avec les chapitres 4, 6 et 11. Avatawork peut devenir le poste de travail commun et le point d'accès aux capacités AX. Codex apporte un moteur de travail ; les connaissances, règles, validations et intégrations AX doivent être conservées, raccordées ou développées. L'intégration technique seule ne livre pas les quatre produits métiers.

## Trois niveaux à distinguer

1. **Plateforme Avatawork commune à tous les clients** : comptes, workspaces, droits, projets, tâches IA, bibliothèque de compétences, documents et versions, connexions, validations, journal et consommation.
2. **Configuration Agence X** : BU, rôles, marques, méthodes, modèles de livrables, seuils de validation, taxonomie, connecteurs choisis. Les données AX ne deviennent pas des données globales du SaaS.
3. **Applications et systèmes métiers** : app vidéo existante, gestion des projets, comptabilité, publication sociale, stockage, identité et BI. Ils restent responsables de leurs données et opérations. Les raccorder par interfaces contrôlées ; choisir une seule autorité pour chaque objet métier.

Les produits AX peuvent être des espaces et parcours spécialisés dans Avatawork. Ils n'exigent pas chacun une application ou un moteur IA distinct. Un besoin de séparation d'accès ou d'exploitation peut néanmoins justifier un service distinct.

## Du poste Claude au poste Avatawork

| Fonction dans la doctrine, ch. 6 et 11 | Traduction proposée | Ce qui reste à réaliser ou qualifier |
|---|---|---|
| Conversation et rédaction | Conversation reliée aux tâches Codex, sources, progression et livrables | UX Avatawork ; qualité française, longueur et fidélité à comparer sur cas réels |
| Projects Claude | Espaces par client, mandat et projet, avec références et consignes | Partage explicite, droits fins, contexte sélectionné ; aucune migration automatique promise |
| Skills Claude | Compétences métier AX versionnées et publiées dans le workspace | Adapter instructions, scripts et outils ; tests de qualité ; propriétaire et retour à une version antérieure |
| Artifacts | Aperçu des documents, fichiers téléchargeables et versions dans Avatawork | Moteurs de génération et rendu, stockage privé ; contenu exécutable isolé |
| Connecteur vers AX Gateway | Outils MCP autorisés, fournis par la passerelle métier | Identité utilisateur transmise et vérifiée côté serveur ; droits par action et ressource |
| Administration des sièges | Membres nominatifs, rôles et budget du workspace | Administration SaaS ; suivi individuel et par BU sous droits ; pas d'identifiant collectif |
| Choix du meilleur outil au trimestre | Évaluation des résultats et coûts sur corpus agence | Garder les méthodes et données exportables ; un autre moteur n'est pas interchangeable sans qualification |

Un « Plugin » de la doctrine est une capacité métier. Ce n'est pas nécessairement un plugin du catalogue Codex. Il peut associer un skill, un formulaire, un workflow et quelques outils. Le catalogue de compétences AX doit être administré par Avatawork ; ne pas le faire dépendre des méthodes d'installation de plugins Codex signalées en développement.

## Possibilités pour tout le portefeuille

Effort relatif proposé après le socle générique : M = adaptation ciblée ; L = module métier et intégration ; XL = plusieurs frontières de sécurité ou systèmes. Il ne s'agit ni d'un devis ni d'une durée. Chaque ligne est une cible à construire/qualifier.

| Domaine / référence doctrine | Valeur et expérience dans Avatawork | Réalisation réaliste et dépendances | Effort / limite |
|---|---|---|---|
| AX Brain — ch. 4, 6, 11 | Retrouver un process, préparer une reco, consulter les références de marques avec sources | Recherche documentaire filtrée par droits, extraction/OCR si besoin, versions et citations ; skill de réponse documentaire | L. Le moteur seul ne connaît pas les dossiers. Refus ou signalement lorsque la source manque ; pas de garantie zéro hallucination |
| AX Flow — WF01–06, 09, 27 | Transformer une demande incomplète en brief, projet et validation suivie | Formulaire d'intake, données structurées, machine à états persistante, responsables, notifications et approbations ; raccorder le moteur vidéo s'il est réutilisable | XL. Une tâche IA n'est pas un projet métier ; le statut ne doit pas dépendre d'une conversation |
| AX Revenue — WF07–08 | Préparer un devis et expliquer sa marge avant contrôle humain | Grille tarifaire, calcul déterministe en décimales, règles de seuils, modèle de devis ; lecture de la comptabilité DAF | L/XL selon API. Codex propose et explique ; il ne devient pas le calculateur faisant foi ni la comptabilité |
| AX Trust — WF19–20, 28–33 | Registre, checklists, questions RH, demandes d'accès et incidents | Fournisseur d'identité, MFA, rôles, registre et workflow d'approbation ; révocation des connexions et tâches actives | L. Pas de paie ni de décision RH autonome. Mesures de sécurité exécutées par des services autorisés |
| AX Social — WF10–12 | Préparer calendrier et captions, collecter les retours, produire un rapport | Versions de contenus, validation du client sur version précise, API du fournisseur de publication, collecte de statistiques | XL. Publication et sponsoring conditionnés aux autorisations métier ; disponibilité des API non testée |
| AX Creator — WF13–14 | Shortlist explicable, préparation des contrats et alertes de droits | Réutiliser l'annuaire annoncé, critères documentés, modèles validés et dates de cession | M/L si l'existant est accessible. Aucun contrat « parfait » garanti, pas de scoring opaque ni paiement automatique |
| AX Performance — WF15–17, 26 | Brief média, mémoire des campagnes, synthèse d'anomalies | Imports ou API des plateformes, normalisation des périodes et indicateurs, données calculées, skill d'analyse | L. Rester un module de Brain/Flow ; pas d'optimisation autonome des budgets |
| AX Web — WF18 | Brief site, matrice de contenus, journal de retours et dossier de livraison | Skill et templates, étapes Flow, références documentaires | M. Les capacités de codage de Codex ne changent pas l'exclusion doctrinale d'une usine autonome à sites |
| AX Studio — WF21–25 | Depuis un brief, préparer dossier de production et pièces manquantes | Brancher l'app vidéo existante par API/MCP ; réutiliser talents, contrats, planning et validation ; ajouter CSP séparément | M/L pour raccordement, L pour offline. Ne pas réécrire la verticale vidéo ni promettre montage automatique |
| Executive Cockpit — ch. 4 et 12 | Vue direction des blocages, marges et adoption, avec explications IA | Vues structurées en lecture seule, connecteur BI choisi, dictionnaire de KPI et actualisation visible | L. Les chiffres sont calculés par les systèmes de données ; Codex peut les commenter |
| DAM — ch. 4 et 6 | Retrouver les assets utilisables pour un client, canal et pays | Stockage existant, métadonnées et règles de droits ; séparer assets, texte extrait et index | L. Recherche sémantique ne vaut pas autorisation d'utilisation ; reconnaissance visuelle avancée reste hors V1 |
| Académie et veille — ch. 4, 11, 13 | Méthodes guidées, onboarding, synthèse de veille et contrôle qualité | Bibliothèque de skills, sources de recherche/monitoring achetées, formation et retours utilisateurs | M, puis intégrations. Ne pas construire un nouveau moteur de veille ; tâches planifiées nécessitent un ordonnanceur Avatawork |

## Un workspace partagé avec des accès séparés

L'Agence X possède son workspace, ses membres nominatifs et son enveloppe de crédits. Prévoir : espaces communs de procédures ; BU ; dossiers clients/projets ; espaces restreints DAF/RH ; mandats AX Labs distincts. L'appartenance au workspace ne donne pas accès à tout.

Pour chaque recherche ou action, contrôler côté serveur : workspace, utilisateur, rôle, ressource, mandat/finalité et connexion autorisée. Un identifiant proposé par le modèle n'est pas une preuve d'autorisation. Les résultats de recherche, citations, aperçus, exports, caches et historiques doivent respecter les mêmes restrictions. Réévaluer les droits après révocation et avant une action différée.

Une conversation contenant des éléments confidentiels ne doit pas devenir accessible à toute une BU par un simple partage du projet. Définir les règles de visibilité et de transfert de tâche ; pas de mémoire universelle de l'agence chargée dans chaque requête.

Le client annonceur qui valide un post reçoit un accès invité limité à son livrable, pas le workspace interne. S'il devient lui-même client du SaaS Avatawork, il possède son propre workspace. Les intervenants AX Labs y accèdent par délégation explicite, sans droit automatique issu de leur rôle d'administrateur du workspace Agence X.

## Microsoft : un choix du client, pas une dépendance du produit

La doctrine impose Microsoft pour l'agence dans ses chapitres 5 et 6. La nouvelle consigne signifie qu'Avatawork doit pouvoir servir d'autres environnements ; elle n'ordonne pas de migrer les données AX hors Microsoft.

Proposition : garder SharePoint/Entra comme configuration possible d'Agence X et définir des interfaces génériques pour identité, documents, publication, comptabilité et BI. Chaque fournisseur reçoit son adaptateur, sa gestion des secrets et ses tests de droits. Un autre client pourra utiliser d'autres services si leurs interfaces et contrats le permettent. Cela n'implique pas que tous les connecteurs sont déjà disponibles.

Ne pas ramener tous les fournisseurs au plus petit dénominateur commun : afficher les capacités réellement disponibles (lecture, recherche, écriture, historique, validation) et leurs limites. Prévoir OAuth personnel ou connexion organisationnelle selon le service, jamais un compte omnipotent transmis à tous les agents.

## Exemple complet : un devis

1. Une cheffe de projet ouvre le dossier autorisé et demande de préparer un devis depuis un brief.
2. Une compétence AX identifie les champs manquants et demande des précisions.
3. La passerelle lit les références tarifaires et données autorisées ; un service de calcul produit les montants et la marge.
4. Codex prépare le document et explique les hypothèses. Avatawork conserve le brouillon et sa version.
5. La personne habilitée examine la marge et approuve cette version.
6. L'envoi passe par un outil contrôlé qui vérifie encore les droits et la preuve d'approbation. Une modification du montant invalide l'accord précédent. Une relance technique ne doit pas envoyer deux fois le devis.

La règle « l'humain décide » devient donc une propriété du logiciel. Un prompt ou une approbation technique Codex ne remplace pas le circuit d'approbation métier.

## Ce que le remplacement de Claude change dans la doctrine

- Ch. 6/11 : nommer Avatawork comme poste commun ; décrire le moteur et l'AX Gateway séparément. Remplacer la dépendance aux Projects/Artifacts Claude par les fonctions requises et leur recette.
- Ch. 5/6 : distinguer les choix Microsoft de l'Agence X des capacités multi-fournisseurs du SaaS. Séparer également l'identité professionnelle de l'identifiant technique local nécessaire aux traces Avatawork.
- Ch. 11 : remplacer le budget de sièges Claude d'usage courant par le coût réel du service Avatawork, des API, de l'hébergement et du support. Les tarifs du document sont une hypothèse historique, pas des tarifs actuels vérifiés. Aucune économie démontrée à ce stade. Les outils de développement du Pôle constituent un autre budget.
- Ch. 9 : cartographier réellement les flux Avatawork → OpenAI → outils et stockage. Le nom Avatawork ne rend pas les traitements « internes ». Les affirmations juridiques générales du document ne sont pas validées par cette étude et demandent une revue adaptée aux contrats et traitements réels.
- Ch. 13/14 : maintenir propriétaires métier, formation, adoption et révision des compétences. La centralisation ne dispense pas de ces responsabilités.
- Ch. 16–19 : séparer l'Agence X cliente, AX Labs opérateur de prestations et Avatawork éditeur/exploitant. Les responsabilités contractuelles et droits sur les méthodes réutilisables sont à préciser ; aucune propriété juridique commune présumée.

## Réutilisation et AX Labs

Le principal potentiel est de transformer les méthodes validées en packs métiers configurables : instructions, templates, schémas de données, règles et outils requis. Ne jamais copier les documents, tokens, historiques ou données clients dans un pack distribué à une autre entreprise.

L1 peut utiliser Avatawork pour ses diagnostics et restitutions. L2 peut configurer les processus d'un workspace client. L3 peut opérer des capacités sous mandat, avec support et budget mesurés. L4 peut proposer des packs réutilisables une fois leur maturité démontrée. Le simple remplacement du poste de travail ne prouve pas la maturité commerciale des agents ni ne change automatiquement le calendrier de la doctrine.

## Ordre conseillé et preuves de remplacement

1. Vérifier les interfaces de l'app vidéo et du socle annoncés ; comparer à Avatawork afin d'éviter deux moteurs de statuts, deux annuaires ou deux circuits de validation.
2. Définir le workspace AX, les périmètres d'accès et les sources ; traiter le support production App Server dans le lot D00 existant.
3. Préparer les cinq compétences transverses préconisées par la doctrine : analyse de brief, synthèse, compte rendu, préparation de livrable, contrôle qualité. Corpus fictif/anonymisé avant validation des traitements sensibles.
4. Construire une chaîne métier complète Brain → Flow → Revenue, en réutilisant la verticale vidéo quand pertinent. Les compétences peuvent être livrées progressivement sur un socle conçu pour l'exploitation complète.
5. Étendre Social et les modules métiers selon l'usage et la disponibilité des connecteurs. Vérifier la qualité avant de retirer le poste Claude : pas de bascule sur une simple équivalence de noms de fonctions.

Recette indispensable : qualité des livrables français et des sources ; absence de fuite entre utilisateurs/mandats ; blocage sans validation et sur validation périmée ; annulation et reprise sans doublon ; fidélité des montants et KPI ; coûts attribuables ; facilité d'usage comparée sur tâches identiques. Les objectifs de temps/adoption de la doctrine sont des cibles internes à mesurer, pas des gains garantis par Codex.

## Appuis officiels et limites de preuve

- [Codex comme plateforme](https://developers.openai.com/blog/codex-as-a-platform) : intégration dans une application, contexte/outils et contrôles propres au produit ; confirme le principe technique, pas la couverture métier AX.
- [App Server](https://learn.chatgpt.com/docs/app-server) : tâches et événements, découverte/invocation de skills, apps ; présence de restrictions expérimentales. Le référencement d'un outil ne prouve pas son accessibilité au compte Avatawork. Voir aussi la [revue du support production](evidence/production-support-review.md).
- [MCP](https://learn.chatgpt.com/docs/extend/mcp) : branchement de services et configuration d'authentification/outils ; n'assure pas à lui seul l'isolation des clients ni l'exécution des règles métier.

Lecture du HTML comme texte, sans exécuter ses scripts. Aucun test API, migration, connexion externe ou audit juridique effectué. L'analyse étend les besoins produit du dossier ; elle ne valide pas les hypothèses techniques ouvertes et ne modifie pas automatiquement le plan de développement.
