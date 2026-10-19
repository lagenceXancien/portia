# Vérification du support production — 8 septembre 2026

## Conclusion

Intégration produit documentée ; support production de notre configuration non confirmé. D00-A reste ouvert. Cette conclusion ne constitue ni une interdiction juridique ni une validation contractuelle.

## Sources consultées

1. [Codex as a platform](https://developers.openai.com/blog/codex-as-a-platform), sections « An open harness » et « Choose the right integration layer » : OpenAI recommande App Server pour intégrer un agent dans un produit. L'application conserve son interface, son contexte et ses outils. Le programme local et les services de modèles sont distincts. Cela confirme la pertinence fonctionnelle de l'architecture, pas ses garanties de support.
2. [App Server](https://learn.chatgpt.com/docs/app-server), sections « Connect a remote Code Mode host » et « Protocol » : avertissement visant la commande App Server et WebSocket ; stdio documenté comme transport par défaut. Aucune exemption explicite de stdio trouvée dans ces sections.
3. Même page, « Experimental API opt-in » : surface stable distinguée des méthodes expérimentales. Cette distinction ne suffit pas à établir un engagement d'exploitation production.
4. Même page, « Initialization » : contact OpenAI demandé pour faire reconnaître un nouveau client destiné aux entreprises dans les journaux de conformité. Ce référencement ne doit pas être confondu avec une certification de l'application.

## Action restante

Demander une clarification officielle sur le support de stdio et le référencement du client. Une recherche documentaire ne peut pas produire une garantie absente des sources. Aucun contact effectué, aucune clé consultée et aucun appel payant lancé.

### Message prêt à transmettre

Objet : Clarification du support production — intégration Codex App Server dans Avatawork

Bonjour,

Nous préparons l'intégration de Codex dans Avatawork, un SaaS pour des organisations disposant chacune d'un workspace. Avatawork fournit l'interface, les droits d'accès et les crédits clients ; les appels OpenAI sont financés par notre compte API.

Nous envisageons d'exécuter Codex App Server sur notre infrastructure, en connexion locale stdio avec notre backend d'exécution, sans exposer son transport WebSocket. Nous prévoyons des environnements de travail isolés et une version épinglée ; la version locale observée est 0.153.4, sans présumer qu'elle est la version à retenir en production.

Votre documentation recommande App Server pour intégrer Codex dans un produit, mais la section « Connect a remote Code Mode host » indique également une restriction de support production pour la commande App Server et WebSocket.

Pouvez-vous préciser :

1. Cette restriction concerne-t-elle aussi notre configuration locale stdio, sans hôte Code Mode distant ?
2. Quelle version et quelle configuration sont prises en charge pour cet usage en production ? Quelles modalités de compatibilité et de support s'appliquent ?
3. Quelle procédure devons-nous suivre pour référencer Avatawork comme client d'entreprise via clientInfo.name, conformément à la section « Initialization » ?

Sources : https://learn.chatgpt.com/docs/app-server et https://developers.openai.com/blog/codex-as-a-platform

Merci de nous orienter vers la documentation ou l'équipe pouvant confirmer précisément ces points.

## Incidence sur le plan

Préparation et développement indépendant du moteur possibles ; validation production toujours suspendue à cette clarification et aux autres critères de livraison. Aucun remplacement automatique par un SDK : sa pertinence et ses garanties demanderaient leur propre vérification.
