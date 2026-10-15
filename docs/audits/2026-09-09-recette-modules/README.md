# Recette locale — Veille, Composio, SharePoint et AX BRAIN

9 septembre 2026, compte admin Yves Sieni, espace **l’Agence X**, `https://avatawork.localhost`. Base de livraison : `83a0c482`; correctifs locaux sur `codex/recette-fiabilite-modules`. Les correctifs de cette recette ne sont pas encore publiés sur main ou en préversion.

## Verdict

**Clôture globale refusée en l’état.** Les parcours réels ont révélé des défauts bloquants malgré des tests unitaires majoritairement verts. Plusieurs défauts sont corrigés et rejoués avec succès ; la Veille planifiée et le traitement des imports SharePoint doivent encore être stabilisés. La recette ne démontre pas un fonctionnement à 100 %, ni une couverture exhaustive des droits, des fournisseurs et des notifications.

## Parcours exécutés

| Module | Actions réelles | Résultat vérifié |
|---|---|---|
| Veille | Création d’une veille URL sur le blog Hugging Face, notifications désactivées, lancement manuel, lecture des signaux et preuves, pause, relecture de l’historique | Création 201, lancement 202, pause 200. Une exécution manuelle terminée ; l’exécution planifiée reste bloquée. Trois signaux affichés. |
| Composio | Lecture/enregistrement de la configuration existante, écran des connexions, action Gmail depuis le chat | Gmail connecté. Première tentative impossible car l’action était masquée par la limite alphabétique. Après correction, `GMAIL_LIST_LABELS` réussit le 09/09 à 14:24:01, durée fournisseur 4 307 ms, confirmée dans `composio_execution`. Aucun courrier envoyé. |
| SharePoint | Configuration admin, cockpit de l’espace, sélection d’une bibliothèque et navigation dans ses sous-dossiers | Configuration locale 6/6 ; consentement existant prêt. Navigation initialement cassée (400 + erreur PHP fatale). Après correction : racine et sous-dossiers répondent 200 et sont sélectionnables. |
| AX BRAIN | Diagnostic utilisateur, recherche générale puis question sur « Arrivée d’un X », régénération, clic d’une citation | Initialement abstention malgré récupération de passages. Après correction, réponse citée distinguant la procédure demandée de l’onboarding informatique effectivement trouvé. Le clic arrive sur l’authentification Microsoft ; ouverture du PDF non achevée à cause d’une interface d’extension Chrome bloquant l’automatisation. |

## Correctifs réalisés et vérifiés

1. **Erreur Graph transformée en erreur PHP fatale.** `ExceptionMiddleware` passait un entier à une réponse exigeant `StatusCode`. Conversion sûre avec repli 502. Rejeu : réponse JSON 400, puis disparition du 400 après correction du sélecteur.
2. **Bibliothèques SharePoint anciennes sans identifiant de racine.** Le navigateur envoyait `parent_id=null` littéralement. Résolution via l’alias `root`, puis mémorisation de l’identifiant réel, pour les modes bibliothèque et sous-dossier. Rejeu racine et sous-dossiers : 200.
3. **Actions Gmail usuelles invisibles.** Les 20 premières actions du catalogue étaient prises dans l’ordre alphabétique : `GMAIL_LIST_LABELS` était en position 35 et `GMAIL_SEND_EMAIL` en position 49. Priorité aux opérations courantes avant plafonnement ; permissions lecture/écriture conservées. Action de lecture rejouée et confirmée en base. L’envoi n’a pas été testé.
4. **Résultats AX BRAIN coupés au milieu de leur JSON.** La limite commune de 60 000 caractères détruisait le contrat passages/citations et produisait `INVALID_TOOL_RESULT`. Les grands résultats sont désormais réduits structurellement en conservant leurs références et un JSON valide. Le garde de citations reste actif. Rejeu : réponse avec références et sources ouvrables.
5. **Statut AX BRAIN trop coûteux.** Chargement groupé des décisions d’accès et des relations documentaires : environ 399–407 requêtes SQL avant, **27 après** sur le même endpoint. Contrôles de version, expiration, utilisateur et espace conservés. Temps final observé encore voisin de 2 secondes en local ; ce n’est pas une garantie de performance en charge.
6. **Assistant Veille silencieux sur un champ requis vide.** Message explicite « Ajoutez au moins une URL à surveiller », placé près de la continuation. Absence de soumission et maintien à l’étape 2 vérifiés ; reprise à l’étape 3 après saisie.
7. **Cases de notification absentes de l’arbre accessible.** Remplacement de `display:none` par un masquage visuel accessible et indication de focus. Les deux cases sont désormais repérables et manipulables comme de vrais contrôles.
8. **Preuves Veille réduites à une clé de stockage `.raw`.** Présentation des pages collectées et de leur extrait, avec filtrage des URL HTTP(S). Cela améliore la consultation, mais ne résout pas la qualité de justification de chaque signal.

## Réserves empêchant la clôture

| Priorité | Constat | Preuve et condition de clôture |
|---|---|---|
| P1 | **Veille planifiée sans état terminal ni erreur.** | Run planifié démarré à 14:03:02, toujours `running/analysis`, `completed_at=null`, `errors=[]` lors de la vérification finale, plus de 40 minutes après. Run manuel 14:03:06–14:03:10 réussi. La veille est laissée en pause. Identifier l’interruption, garantir un état terminal/reprise après perte du processus et rejouer un cycle planifié complet. Le planificateur Windows limite une invocation à 10 minutes ; son rôle causal n’est pas établi. |
| P1 | **Justification éditoriale Veille insuffisamment précise.** | Le signal Granite 4.2 renvoie à la page d’index Hugging Face ; l’extrait présenté concerne d’autres titres. L’extrait de page ne prouve donc pas ce signal. Conserver un passage pertinent et une URL d’article par affirmation, puis confronter plusieurs signaux aux sources originales. |
| P1 | **Corpus SharePoint partiellement traité et diagnostic insuffisant.** | Carte « Disponible » avec 109 documents indexés, 8 en traitement, 1 en attente et 1 534 en erreur. En base, 11 jobs actuellement en échec : 2 `IMPORT_FAILED`, 1 `IMPORT_MIME_MISMATCH`, 3 `IMPORT_NO_EXTRACTABLE_TEXT`, 5 `IMPORT_POLICY_FAILED`. Le compteur inclut aussi les échecs de découverte/réservation du curseur : il ne doit pas être assimilé à 1 534 jobs actuels. Expliquer ces catégories, traiter/reclasser les erreurs et rejouer la synchronisation jusqu’à un bilan explicite et stable. |
| P2 | **Coût et durée des réponses fragiles.** | Plusieurs `credit_reservation.estimate_exceeded` pendant les parcours. La régénération AX BRAIN a demandé plusieurs recherches et environ deux minutes ; le compteur cumulé de la conversation atteint 335,66 crédits. Vérifier le calcul de réservation, informer du coût et borner les recherches répétées. |
| P2 | **Clarté de l’interface.** | La connexion Gmail ne précise pas l’identité distante ; descriptions de connecteurs en anglais ; le statut « disponible » masque l’import partiel ; le compositeur occupe une grande partie du petit écran de bureau. Prévoir une revue responsive et clavier complète. |

## Couverture non acquise

Le dernier contrôle relève également deux avertissements `sharepoint_source_sync_interrupted`, à 14:53:48 et 14:54:38, avec `MicrosoftTokenEndpointException`. La cause précise reste à établir ; un cycle de synchronisation terminé et la récupération après échec doivent être vérifiés avant clôture. Ces avertissements persistent en arrière-plan malgré le succès du contrôle HTTP de capacité mentionné ci-dessous.

- Outlook n’était pas connecté : OAuth, lecture et écriture Outlook non validés.
- Pas de nouveau consentement Microsoft, de changement de droits réels, de révocation ni de test interactif avec un autre membre : demande respectée de rester admin dans son espace. Les tests automatisés de sécurité ne remplacent pas ces essais.
- Pas d’envoi de courrier, d’alerte externe ou de digest ; les notifications de la veille de recette ont été désactivées avant création.
- Pas de validation exhaustive de l’import de tous les formats, du retrait d’une source existante, du cycle de mise à jour documentaire ni de la charge simultanée.
- Configuration de préversion différente du local : la préversion n’avait pas les connexions nécessaires. Les résultats locaux ne certifient pas cet environnement.

## Vérifications techniques

- Suite PHP complète : **2 577 tests exécutés**, 2 ignorés, un seul échec initial de couverture du catalogue français. Catalogue complété, les **17 tests de couverture française repassent**. Pas de deuxième exécution complète inutile après ce changement de catalogue.
- Suite RAG ciblée après optimisation : **141 tests, 675 assertions**, succès ; expiration et version des décisions groupées couvertes.
- Suite JavaScript complète : **592 tests**, seul échec initial sur les catalogues générés désynchronisés. Génération effectuée ; les **8 tests du fichier concerné repassent**. Les **69 tests Veille/SharePoint** passent aussi.
- Build Vite final réussi. Avertissements existants sur `::highlight` et taille de bundle ; `git diff --check` sans erreur.
- Traces suivies pendant les interactions : logs applicatifs, erreurs PHP/Apache et performance HTTP/SQL. Le dernier contrôle de capacité retourne 200 avec 27 requêtes SQL, sans nouvelle erreur applicative. Les erreurs transitoires de développement (assets déjà chargés, première requête groupée Doctrine) ont été corrigées avant ce contrôle.

## Pièces de recette

- [Veille : exécution planifiée bloquée](evidence/17-veille-execution-bloquee.png)

- [SharePoint : état partiel initial](evidence/30-sharepoint-erreurs.png)
- [SharePoint : arborescence après correction](evidence/32-sharepoint-arborescence-corrigee.png)
- [Gmail : exécution réelle après correction](evidence/21-gmail-execution-corrigee.png)
- [AX BRAIN : réponse citée après correction](evidence/33-axbrain-citations-corrigees.png)
- [Veille : source lisible, justification encore insuffisante](evidence/16-veille-preuves-corrigees.png)

Les observations détaillées et horodatées restent dans `var/recette-modules-20260909/local-observations.jsonl`. Elles regroupent les requêtes apparues entre deux contrôles ; d’autres onglets locaux peuvent contribuer au trafic. Ne pas attribuer chaque requête à un seul clic sans identifiant de corrélation.

## Corrections et reprise de recette — 9 septembre, 16 h–17 h UTC

Travail local sur `codex/recette-fiabilite-modules`, compte admin, espace l’Agence X. Ces changements ne sont pas encore livrés en préversion. La clôture à 100 % reste refusée tant que les vérifications ci-dessous ne sont pas terminées.

- **Retour OAuth** : après le consentement Outlook réalisé par l’utilisateur, le callback revenait sur `http://localhost`, provoquant une nouvelle connexion Avatawork. L’option locale du site pointe maintenant sur `https://avatawork.localhost` ; une nouvelle résolution du callback confirme cette origine. Aucun calcul depuis un en-tête Host non fiable n’a été ajouté. Le parcours OAuth complet n’a pas été rejoué après ce réglage, afin de conserver la connexion opérationnelle.
- **Catalogue Composio** : Outlook était connecté mais les actions de lecture étaient absentes. Le catalogue ne chargeait que ses 100 premières actions, puis l’assistant ne recevait que les 20 premières. La pagination est maintenant parcourue, dédupliquée et protégée contre les curseurs répétés ; le cache change de version. Lecture, brouillons et autres opérations courantes Outlook sont prioritaires dans la limite existante.
- **Preuves Composio réelles** : Gmail lecture et brouillon réussis ; Outlook `LIST_MESSAGES` réussi à 17:04:46 (2 050 ms), puis `CREATE_DRAFT` réussi à 17:06:56 (2 601 ms). Le chat confirme chaque résultat. Aucun courriel envoyé. Pas de nouvelle erreur applicative observée pendant ces opérations. Conversation de recette : `01a0870f-0e11-7127-9ca5-828590e9abc8`.
- **Veille** : récupération des exécutions interrompues, verrou de processus local observable et progression de chaque étape persistée. L’exécution planifiée initialement bloquée a été reprise et terminée ; un nouveau cycle planifié a réussi de 16:44:06 à 16:44:20. Les trois exécutions de recette sont terminales, sans erreur. La veille de recette est remise en pause, notifications désactivées.
- **Preuves éditoriales** : citation exacte conservée en base et exposée au navigateur ; suppression du faux rapprochement avec le début d’un autre extrait. Une citation trop courte ne déclenche plus une analyse développée sans matériau suffisant. Les 16 articles de cette seule veille de recette ont été alignés sur cette règle. Captures : `evidence/40-veille-reprise-terminee.png`, `evidence/41-veille-citation-conservee.png`.
- **SharePoint** : erreurs du fournisseur de jetons classées pour permettre la reprise ; deux anciens PDF en échec technique importés avec succès. Extraction du texte des tableaux Word ajoutée. Les échecs restants de documents testés correspondent à du texte absent ou à une incohérence MIME ; les contrôles de sécurité sont conservés. L’interface indique explicitement la disponibilité partielle et les catégories d’échec.
- **Concurrence et cron** : verrou MySQL par source et relecture du curseur après acquisition, libération même si la relecture échoue. Le suivi cron utilise une lecture scalaire récente, sans dépendre d’une entité conservée dans un processus long. Vérification locale : lecture fraîche activée, cron sain.
- **Synchronisation incomplète** : dernier lot manuel interrompu par `GRAPH_TIMEOUT`, avec curseur conservé : 5 971 éléments découverts, 114 dossiers/pages en attente, 1 526 échecs historiques de découverte. Ce total historique ne doit pas être confondu avec les neuf travaux d’import en échec. La découverte intégrale et les causes de tous ces échecs historiques ne sont pas validées.
- **Crédits** : réservation de conversation tenant compte de l’historique et des tours d’outils ; nombre de tours borné pour les conversations avec connaissances. Il s’agit d’une estimation, pas d’une garantie de coût maximal.
- **Migrations** : 46300 appliquée pour la citation ; 46200 rendue reprenable après une création de colonne déjà effectuée, sans écraser une opération active existante. Base locale : 122 migrations appliquées, aucune en attente.

### Validation et limites restantes

- Composio : 101 tests / 193 assertions réussis, incluant pagination et curseur répété.
- SharePoint : 49 tests / 170 assertions réussis, incluant concurrence et libération du verrou.
- Suite PHP complète : 2 589 tests / 43 136 assertions, deux tests ignorés, une erreur de suppression de fichier temporaire Windows. Le test concerné réussit en relance isolée (1 test / 2 assertions). La suite complète n’est donc pas présentée comme intégralement verte.
- Suite JavaScript : 592 tests réussis ; build Vite réussi avant les dernières corrections exclusivement PHP. `git diff --check` sans erreur.
- AX BRAIN disposait déjà d’une réponse citée vérifiée ; son nouveau contrôle navigateur a été empêché par plusieurs délais de l’outil de navigation, y compris après réinitialisation. Ne pas le présenter comme revérifié après les derniers changements.
- Envois réels Gmail/Outlook et notifications de veille non effectués : brouillons prêts, autorisation d’envoi toujours absente. Le consentement Outlook a été finalisé par l’utilisateur après le blocage de l’action de consentement par la revue automatique des permissions.
- Reprise après `GRAPH_TIMEOUT` vérifiée : lot suivant disponible, code d’erreur nul, progression conservée et attente réduite à 105 dossiers/pages. La découverte intégrale reste incomplète.
- Il reste à terminer la découverte SharePoint, refaire le contrôle AX BRAIN dans le navigateur et le retour OAuth complet, puis valider les envois explicitement autorisés avant clôture et livraison.

## Investigation approfondie — 9 septembre, 17 h 30–18 h UTC

Cette section remplace les limites de découverte et de contrôle AX BRAIN décrites ci-dessus.

### Résultats observés

- **AX BRAIN retesté dans le navigateur** : nouvelle requête dans la conversation `01a08690-1de3-7318-985a-1b50e48dda15`, cinq étapes d’onboarding informatique, références au PDF source et limite explicite au volet informatique. Un appel de recherche terminé, trace `managed_rag_context_parsed` à 17:31:21, aucune nouvelle erreur applicative observée pendant cette réponse. Coût affiché de la conversation passé de 335,66 à 464,31 crédits. Les citations exposent le titre et les pages 1–3.
- **Document original non vérifié visuellement** : Microsoft demandait la configuration d’un moyen de vérification pour `yves@lagencex.com`, terminée par l’utilisateur. La session SharePoint est ensuite ouverte. L’outil navigateur a toutefois bloqué l’URL du PDF par sa politique de sécurité ; aucun contournement n’a été tenté.
- **Découverte complète atteinte** : un lot a confirmé `pending=0`, `discovery_complete=true`, 6 001 éléments comptabilisés. Le cycle suivant a démarré automatiquement selon la configuration de rafraîchissement. Les 1 526 échecs historiques étaient des événements de découverte antérieurs aux imports, pas une preuve de 1 526 fichiers distincts corrompus. Leur détail historique n’est pas récupérable depuis ce seul compteur.
- **Neuf états d’indexation orphelins** : huit documents indiquaient « indexing » depuis environ quatre jours, un « unknown_outcome » depuis environ sept jours. Pourtant leurs opérations actives étaient terminales : une terminée et huit échouées. Le rapprochement ordinaire sélectionnait zéro de ces opérations. Après correction, le cron a rétabli un document disponible et huit échecs explicites. État vérifié : **109 prêts, zéro indexation fantôme, huit échecs d’indexation**, auxquels s’ajoutent les neuf échecs d’import déjà diagnostiqués.
- **Interface vérifiée après build** : « Disponibilité partielle · 109 documents indexés · 17 en erreur : 3 sans texte extractible · 1 format incohérent · 5 contrôle de contenu refusé · 8 échecs d’indexation ». Une nouvelle découverte périodique peut être en cours sans annuler le succès du cycle terminé.
- **Un import réellement bloqué** : `01a08422-c6fe-714b-a4d4-163b70fdb6b7`, PDF de 8 709 635 octets, en file depuis 03:07:46, zéro tentative. Le dépôt le retrouve et le sélectionne. L’espace est dans le pilote Temporal, avec `SHAREPOINT_IMPORT_ORCHESTRATOR=temporal` et l’adresse locale `127.0.0.1:7233` ; aucune écoute TCP n’y a été observée. Le cron ignorait l’échec de soumission sans journalisation.

### Corrections réalisées

- Nouvelle tentative bornée pour `TOKEN_ENDPOINT_UNAVAILABLE` avant tout envoi Graph, en revérifiant les autorisations ; aucune nouvelle tentative pour une autorisation révoquée.
- Une première page lente mais réussie fait désormais avancer au moins un élément du curseur, même après la limite de temps du lot, pour éviter de relire indéfiniment la même page.
- Les catégories d’échec de découverte, d’import et d’indexation sont représentées dans les diagnostics affichés.
- Le dépôt d’opérations inclut les opérations terminales contrôlant encore un document inachevé. Le rapprochement répare seulement ce document, sans nouvel appel fournisseur, sans doubler la facturation et sans modifier une version plus récente ou un document devenu obsolète.
- L’indisponibilité de soumission Temporal produit désormais une trace `sharepoint_import_orchestrator_unavailable` avec un code sûr et une référence d’espace hachée.

### Vérifications et limites

- Graph : 8 tests / 16 assertions ; rapprochement RAG : 10 tests / 36 assertions ; dépôt RAG SQLite : 9 tests / 22 assertions.
- SharePoint : 50 tests / 176 assertions, incluant une page retardée de plus de 15 secondes. Après ajout de la trace Temporal : test ciblé réussi, 1 test / 5 assertions.
- JavaScript Sources SharePoint : 20 tests réussis ; build réussi avec les avertissements CSS et bundle déjà connus.
- **La revue automatique a refusé la reprise effective du PDF en file**, considérant que le transfert de contenu privé vers Pinecone exige une autorisation explicite. L’utilisateur a reçu une demande nommant le fichier et la destination. La reprise, un changement de mode susceptible de déclencher cet import et le redémarrage d’un worker consommant cette file restent en attente de cet accord.
- Les huit échecs d’indexation sont maintenant visibles, mais ne sont pas présentés comme réimportés avec succès. Les neuf erreurs de contenu restent à traiter selon la nature des documents. Pas de clôture à 100 %, pas de déploiement de ces corrections locales.

### Reprise explicitement autorisée — 18 h UTC

L’utilisateur a autorisé la reprise du PDF en file vers Pinecone. Le traitement standard de cet import précis a été exécuté, sans modifier le mode Temporal global. Microsoft a répondu `GRAPH_NOT_FOUND` avant le transfert ; le travail est désormais `failed`, zéro import en file, plutôt qu’une attente silencieuse. La suppression du fichier n’est pas établie : référence périmée ou indisponibilité d’accès restent possibles. Le serveur Temporal local n’écoute toujours pas sur le port 7233. Le blocage navigateur du PDF cité, distinct de ce fichier d’import, n’a pas été contourné.
