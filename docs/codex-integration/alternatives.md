# Alternatives et réversibilité

Le choix utilisateur reste App Server/API. Ce tableau ne le remplace pas ; il indique les conséquences si U01 ou U03 ne peuvent pas être résolues. Pas de scores/poids/coûts inventés.

| Option | Valeur / compromis | État de preuve |
|---|---|---|
| Conserver l'existant | Aucune nouvelle dépendance ; ne fournit pas le parcours de délégation demandé | Code actuel observé ; insuffisant pour la cible |
| Améliorer les workflows déterministes et l'IA actuelle | Contrôle des actions et coûts plus explicite ; travail d'orchestration à réaliser | Briques locales présentes ; capacités complètes non implémentées |
| App Server/API, intégration contrôlée | Reprend le moteur Codex et son protocole interactif ; dépendance de maturité et d'exploitation | Option retenue ; E01/U01, U03 et qualification à résoudre |
| SDK Codex | Peut simplifier l'intégration serveur de tâches ; ne présumer ni parité interactive ni suppression de la dépendance App Server | E09 ; SDK Python décrit comme stable mais contrôle App Server, contradiction de support à conserver |
| Construire sur une API de modèle et outils maison | Plus de contrôle du cycle d'appel ; davantage de code agentique à posséder | Alternative non évaluée ici, nécessite étude de contrats et nouvelle décision |
| Offre hybride | Garder tâches simples actuelles et tâches complexes Codex ; moins de migration mais deux chemins à tester | Architecture proposée, tests de routage et économie nécessaires |

Critères de réexamen : valeur métier, délai de réalisation, TCO 3/5 ans, droits/données, sécurité, conformité, disponibilité, compétences, exploitation, adoption, dépendance fournisseur et coût de sortie. Baselines et poids manquent ; aucun classement chiffré légitime.

Le contrat `AgentEngine`, les événements métier, fichiers, sources et ledger restent Avatawork. Une alternative ne doit jamais conduire à prétendre reprendre exactement l'historique interne Codex ou fournir les mêmes plugins sans vérification. Ne développer qu'un adaptateur moteur au départ ; l'indirection vise une frontière claire, pas une plateforme multi-moteurs spéculative.
