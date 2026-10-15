# Décision d'architecture — Avatawork et Codex

Version : 1.1 ; auteur : analyse Codex ; propriétaire produit : demandeur ; responsables techniques et relecteur indépendant : à désigner.

Niveau de décision : Investment-grade  
Statut : HOLD pour l'ouverture production ; plan de développement complet livré  
Confiance : Élevée sur les observations locales et restrictions citées ; non établie sur l'exécution API en environnement cible  
Couverture des preuves : Non mesurée  
Inconnues bloquantes : support App Server, hébergement et isolation, coût bornable, droits/modèles API, SLO et volumétrie, traitement des données  
Décisions humaines requises : résolution du support fournisseur, objectifs de service, règles tarifaires, acceptation des risques et recette indépendante  
Validité des sources au : 2026-09-08  
Date de revue : À définir par l'autorité ; nouvelle vérification à chaque changement de runtime, modèle ou contrat.

## Décision déjà prise

[DÉCISION] Le demandeur retient un moteur commun, des compétences métier configurables et des outils contrôlés, sans agent métier séparé par défaut. L'Agence X est un workspace client ; Microsoft est configurable. Voir [ADR 002](adrs/002-shared-engine-capabilities.md). Le nom technique `AgentWork` désigne une tâche IA, pas un produit agent par métier.

[DÉCISION] Le 8 septembre 2026, le demandeur a choisi App Server + clé API Avatawork + crédits/plafonds par entreprise. Cette décision autorise le cadrage demandé ; elle ne fournit pas les preuves manquantes de disponibilité ou de support. L'authentification ChatGPT partagée et le BYOK ne sont pas dans cette livraison.

## Correction des réponses précédentes

[FAIT EXTERNE, E01] L'avertissement production de la page App Server empêche de qualifier ce moteur de supporté en production sans clarification. Son emplacement dans la section Code Mode distant laisse une ambiguïté de portée ; elle est conservée, pas résolue par intuition. `[DONNÉE INTERNE, L01]` Le CLI qualifie également la commande d'expérimentale. Utiliser `stdio` réduit l'exposition réseau ; cela ne constitue pas une preuve de support.

[FAIT EXTERNE, E02] Les API d'installation de plugins ne sont pas à utiliser en production. Un catalogue Avatawork ne devra pas dépendre de ces méthodes. `[DONNÉE INTERNE, L02]` Elles apparaissent pourtant dans le schéma par défaut : preuve qu'un schéma seul ne suffit pas.

[DONNÉE INTERNE, L03] Aucun champ de plafond monétaire ni `max_output_tokens` n'a été trouvé parmi les propriétés directes de `TurnStartParams` inspectées. Cette observation ne prouve pas l'absence de tout réglage ailleurs ; elle interdit de promettre un arrêt financier strict sur cette seule interface.

## Périmètre de livraison

[CONTRAINTE] Une entreprise utilise son compte Avatawork, ses dossiers, ses droits et son solde. Les membres créent des tâches, suivent leur progression, ajoutent des précisions, répondent à des questions, valident des actions, consultent les sources et récupèrent des livrables. Fermeture du navigateur sans annulation. Annulation explicite. Historique, reprise explicite, variantes, exports et notifications. Administration des capacités, des connexions, des dépenses et des incidents.

[HYPOTHÈSE] Le socle réutilise PHP/Doctrine, Access, Billing, WorkFolder, stockage privé et Temporal. Un service TypeScript dédié traduit l'interface privée Avatawork vers App Server via `stdio`. Un nouveau domaine `AgentWork` porte les tâches ; le chat classique reste sur son cycle existant. L'intégration ne remplace pas le front par l'interface Codex.

La livraison inclut des outils Avatawork de recherche/contexte et production de documents, des méthodes métier versionnées, ainsi qu'un système de connexions contrôlées. Une intégration tierce est ouverte seulement lorsqu'elle a son propre contrat et sa recette ; aucune promesse de catalogue universel.

## Non-objectifs explicites

- Exposer un terminal arbitraire ou le JSON-RPC Codex au navigateur.
- Donner à un agent les fichiers du serveur PHP, ses secrets ou la base de production.
- Reproduire Desktop, Sites, Computer Use, voix temps réel et tous les plugins à partir d'une clé API.
- Livrer une orchestration récursive multi-agent avant de pouvoir attribuer et borner ses coûts.
- Garantir une reprise exactement au point CPU interrompu ou un envoi externe « exactly once » sans mécanisme du destinataire.

## Autorisation de livraison

Le plan couvre conception, développement, tests intégrés, qualification préproduction et exploitation. Les gates sont des critères de fin de réalisation, pas un pilote. Les lots indépendants du support fournisseur peuvent être développés ; aucun engagement de date/coût complet ne doit être inventé tant que les entrées du [brief](assumptions.md) manquent.

Si le support requis reste indisponible, conserver les composants métier et remettre le choix de moteur au propriétaire. Ne pas substituer silencieusement un SDK ou Responses en prétendant à une équivalence. Voir [alternatives](alternatives.md).

## Validation et responsabilités

Les tests de [qualification](validation-plan.md) doivent être passés sur la plateforme cible ; le présent dossier ne les signe pas. Produit valide parcours et règles de facturation ; plateforme valide reprise/capacité ; sécurité valide isolation et droits ; finance valide coût et marge ; le responsable des données valide rétention et contrats. Noms et échéances à désigner. Aucune production n'a été demandée dans cette tâche.
