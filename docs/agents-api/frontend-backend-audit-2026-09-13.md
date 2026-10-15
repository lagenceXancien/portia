# Audit des parcours Missions — 13 septembre 2026

## Conclusion

La cohérence complète frontend/backend et la simplicité des parcours ne sont **pas encore validées**. Le précédent jalon de clôture locale ne prouvait pas le fonctionnement dans l’application réellement servie. Cet audit a trouvé des défauts concrets sur cette application, même après les suites locales réussies.

L’audit navigateur utilise désormais exclusivement la session administrateur existante sur `avatawork.localhost`, conformément à la demande de l’utilisateur. Avant cette précision, une session de démonstration isolée avait été utilisée ; elle ne constitue pas une preuve sur le compte réel. Aucun appel fournisseur payant, envoi de message externe ou changement de délégation n’a été effectué. Deux préparations locales de navigation ont été créées dans le compte réel, sans lancement.

## Corrections effectuées

| Écart observé | Correction et preuve | Limite |
|---|---|---|
| `/app/missions` renvoyait une 404 alors que la classe existe. | Reconstruction des caches via `app:cache:warm` ; la page charge ensuite dans le navigateur. | Le déploiement doit reconstruire ces caches. |
| Les API de suivi répondaient en erreur : table `agent_work_record` absente de la base locale. | Migration MySQL `Version46600` examinée en dry-run, puis appliquée : tables nouvelles et colonne nullable de bibliothèque. Le tableau administrateur et les règles chargent ensuite. | Aucune activation du fournisseur ou de production. |
| La bibliothèque ne chargeait pas : Doctrine signalait `AbstractLibraryItemEntity::$id` inconnu. | `MissionSourceCatalogue` trie sur `id.value`, champ réellement mappé. La liste des documents charge avec le compte réel. | Les autres catégories doivent également conserver leurs tests de régression. |
| Une configuration publiée remplaçait les sources confirmées au lancement, y compris une sélection réduite ou retirée. | `MissionService::create` conserve les sources explicitement fournies ; modèle, outils et instructions publiés restent autoritaires. Test de rejet d’une sélection explicite invalide avant réservation. | `resolve` vérifie encore les sources de la configuration ; retirer une source déjà révoquée nécessite une analyse spécifique de ce parcours. |
| Le frontend permettait de changer modèle/outils alors que le backend les remplaçait par la version publiée. | Contrôles désactivés pour une configuration sélectionnée, avec explication. | Le parcours de choix de profils prêts à l’emploi reste à simplifier. |
| « Nouvelle mission » gardait la configuration, des instructions, connexions et éléments de l’ancien fil. | Réinitialisation explicite de ce contexte ; test JavaScript ajouté. | Vérifier encore les états de reprise après une modification concurrente. |
| L’import était un champ fichier natif volumineux dans le composeur. | Bouton « Joindre des fichiers », input masqué et sélection multiple conservée. Vérifié visuellement sur le compte réel et à 390 × 844. | Ce contrôle ne prouve pas les transferts interrompus. |
| Le dossier préparé était intitulé « Source sélectionnée ». | La préparation résout aussi `getName()` et impose le libellé côté serveur. | Les préparations antérieures gardent leur ancien libellé jusqu’à expiration. |

La suspicion initiale sur le nom du champ d’acceptation d’extension de budget a été écartée : le template envoie bien `accept_credit_cap`, attendu par le serveur. Ne pas la compter comme correction.

## Confrontation des vues et des contrats

| Parcours | Preuve disponible dans cet audit | Écart ou contrôle restant |
|---|---|---|
| Accueil Missions / historique | Vue réelle ouverte, état vide, composeur et panneau de documents examinés. | Missions n’apparaît pas dans le menu de l’espace désactivé ; le chat peut pourtant y préparer une demande. Expliquer ce parcours d’attente. |
| Chat → mission | Demande synthétique reprise depuis le composeur réel ; URL avec `preparation_id` uniquement ; aucun lancement. `chat.js` → `mission-preparation.js` → préparations API. | Pièces jointes réelles, conversation existante et perte d’accès non rejouées ici. |
| Dossier → mission | Bouton dans les actions du dossier ; préparation privée avec source retirable constatée. | Le libellé générique a été corrigé après observation. Ne pas présenter une source sans nom à la confirmation. |
| Sources / extraits | Catalogue bibliothèque réel réparé ; comparaison code de préparation, catalogue et admission. | Absence de recherche dans le sélecteur (`sourceQuery` déclaré mais non utilisé). Les extraits demandent des positions en caractères, peu compréhensibles pour un utilisateur ordinaire. |
| Assistant publié | Comparaison `chooseConfiguration`, template et `MissionService::create`. | Les anciens profils épinglés peuvent ne plus apparaître dans `models` courant ; affichage à traiter sans utiliser silencieusement la dernière version. |
| Fil / activité / sous-agents | Lecture du contrat `/history`, de `MissionStore::history` et du template. | Le backend pagine commandes, items, opérations, tentatives, artefacts et sous-agents ; le fil ne rend chronologiquement que les rôles instruction/assistant. Le reste apparaît séparément. La chronologie unifiée demandée n’est pas démontrée. |
| Approbations / budget / participants | Routes et méthodes frontend présentes, noms de champs confrontés. | Pas de mission active réelle dans cet espace. Les boutons ne disposent pas de capacités par action (`can_cancel`, `can_share`, etc.) dans la réponse ; distinguer propriétaire et collaborateur dans l’interface sans attendre un refus serveur. |
| Reprise / arrêt | Lecture des méthodes et états. | Les outils et connexions nécessaires à la reprise doivent être réaffichés depuis la tentative autorisée, pas depuis des réglages restés dans le composeur. Parcours réel non exécuté. |
| Assistants personnels / entreprise | Écran et routes brouillon, révision, publication, retrait présents. | La préparation utilise des réglages secondaires cachés ; elle n’offre pas encore un parcours autonome suffisamment explicite. Pas de publication réelle pendant cet audit. |
| Automatismes / mandats | Formulaire inspecté, `saveAutomation` comparé aux routes. | Afficher le travail, les sources et l’assistant avant consentement ; expliquer l’heure de première occurrence. Les valeurs « chaque jour » seules ne donnent pas une date de prochain départ compréhensible. |
| Comptes / délégations | Écran et méthodes Microsoft/Composio confrontés. | Les lignes existantes affichent principalement le statut ; présenter compte, bénéficiaires, actions et échéance. Ajouter un état vide utile. Aucune permission modifiée. |
| Administration / publication / composants | Compte administrateur réel : vue ouverte, publication dépliée. | Profils et composants exigent du JSON. Le catalogue est administrable techniquement, mais ce n’est pas un assembleur accessible à un administrateur non développeur. |
| Import OpenAI | Champ d’identifiant et bouton de comparaison présents ; route et méthode présentes. | Comparaison réelle non exécutée : appel fournisseur. |
| Conservation / Privacy | Chargement des règles réussi : aucune version et durées non définies ; bouton de chargement des avis contrôlé. | Aucun livrable en examen dans cet espace. Avis, remplacement, suppression et invalidation après changement de version non exécutés ici. |
| Exploitation / vaults / corrections / transferts | Inspection des listes de données et méthodes administratives. | Aucune mission/vault à inspecter dans l’espace : états incertains, rotation, rapprochement et nettoyage non validés visuellement. |
| Mobile / clavier | Vue réelle à 390 × 844, composeur lisible, menu et historique adaptés ; taille initiale restaurée. | Ce contrôle n’est pas un audit complet d’accessibilité : pièges de focus, lecteur d’écran, contraste mesuré, longs historiques et formulaires d’approbation restent à exercer. |

## Expérience attendue

Les tokens `bg-main`, `text-content-dimmed`, `border-line-dimmed`, les classes `button`, les icônes `ti`, ainsi que la primitive `composer-frame-class.twig` sont réutilisés. Cela établit une cohérence de composants, pas une validation automatique de l’ergonomie.

Pour atteindre l’expérience conversationnelle demandée : proposer un assistant prêt à l’emploi identifiable, présenter le contexte et le budget au même endroit, reléguer les paramètres techniques, rendre les décisions dans le fil, préserver une chronologie compréhensible et expliquer les états vides/indisponibles. Cet audit n’a pas effectué de comparaison instrumentée avec les versions actuelles de ChatGPT ou Claude ; il ne revendique pas leur équivalence.

## Vérifications exécutées sur les corrections

- AgentWork : **112 tests, 426 assertions**, réussis.
- JavaScript Missions : **12 tests**, réussis.
- Compilation Vite : réussie, 710 modules ; avertissements existants `::highlight` et taille de bundle.
- Cache de l’application réelle : 664 routes, 118 mappings Doctrine, 311 templates compilés.
- Migration MySQL ciblée : dry-run puis exécution réussis ; aucune suppression de données.
- Contrôles navigateur réels décrits ci-dessus ; aucune preuve de session Agents API réelle.

La suite PHP complète, la suite JavaScript complète, les courses financières, Temporal et les tests multi-entreprises n’ont pas été relancés pendant cet audit. Les résultats historiques ne sont pas attribués aux modifications de ce passage.

## Condition de poursuite

Ne pas conclure « toutes les vues et tous les comportements sont validés ». Terminer les écarts UX/contrats ci-dessus, puis exercer les états de mission avec le compte existant dans un mode autorisé. Ne pas activer artificiellement une qualification fournisseur pour rendre les écrans démontrables. La production reste désactivée.


## Complément — activation locale et simplification dans le compte existant

À la demande de l’utilisateur, le module est activé pour son espace existant uniquement, en recette locale (`var/agent-work-local.json`). Le menu Missions et le statut « Essais locaux » ont été constatés dans sa session administrateur ouverte. Aucun utilisateur supplémentaire, aucun tarif fictif, aucune preuve fournisseur artificielle et aucun lancement payant n’ont été créés. Aucun modèle qualifié n’est actuellement publié : le module est accessible, mais l’exécution reste indisponible et la production reste désactivée.

Corrections de ce passage, qui remplacent les constats correspondants du tableau précédent :

- Administration séparée en Suivi, Assistants, Composants, Importer, Confidentialité et Conservation ; largeur maîtrisée et champs alignés avec les primitives Avatawork.
- Préparation guidée d’un assistant : choix du modèle dans le registre existant, nom, consignes, composants publiés, lecture documentaire et tarifs explicitement saisis. Le JSON devient une option avancée. La publication conserve la revue et la preuve de combinaison.
- Composants : formulaires pour environnement, archive skill/plugin et dépendances ; ordre d’assemblage indépendant de l’ordre de sélection. Les offres et espaces de conservation sont sélectionnables sans identifiants techniques.
- Conversation : choix d’assistant prêt à l’emploi, paramètres techniques secondaires réservés à l’administration, récapitulatif du contexte/budget et état d’indisponibilité expliqué. Une nouvelle conversation réinitialise aussi le choix d’assistant et ses outils.
- Documents : filtre des documents affichés et sélection visuelle d’un passage ; positions en caractères reléguées aux réglages secondaires. La confirmation des passages reste obligatoire.
- Automatismes : demande, assistant et sources explicités avant consentement. Délégations : compte, bénéficiaires, actions et échéance présentés.

Contrôles exécutés : AgentWork 112 tests / 427 assertions ; suite JavaScript 612 tests réussis, puis 16 tests ciblés réussis après la dernière réinitialisation du composeur ; cache 664 routes / 118 mappings / 311 templates ; contrôle des routes OpenAPI sans écart. Compilation Vite réussie avec avertissements CSS et taille de bundle existants.

Contrôles navigateur de ce passage : session administrateur existante ; statut local, formulaire d’assistant, catalogue, conservation ; accueil Missions, options et composeur à 390 × 844 puis retour à la taille normale. Ces vérifications ne constituent pas la validation des états d’exécution, des actions externes, des longs historiques ou des cas Privacy sans données présentes. Les limites d’exécution du tableau initial restent ouvertes tant qu’elles n’ont pas été exercées. Aucun résultat fournisseur réel n’est revendiqué.
