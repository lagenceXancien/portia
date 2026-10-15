# Mise en œuvre après l’audit du 12 septembre 2026

État : historique intermédiaire. Les cinq étapes ont ensuite été fermées localement ; la décision et la campagne finale figurent dans [closure-status.md](archive/closure-status.md). Aucune session fournisseur payante, aucun déploiement VPS et aucun envoi de courriel réel ne font partie de ce relevé.

## 1. Finance et reprises

- Reproduction du règlement initial de 20 rejoué avec un coût de 27 : le montant retourné différait du débit historique. Le règlement lit maintenant le montant effectivement persisté, sous verrou. Le montant absorbé est séparé du débit client.
- Une réservation expirée reste expirée. Une réservation de continuation distincte peut couvrir le budget restant. Une référence répétée ne compte qu’une fois.
- Rafraîchissement des objets immuables sans détacher le workspace de Doctrine. Les champs hérités des documents sont également résolus. Les réservations et règlements relisent le portefeuille et son abonnement sous verrou.
- Corrections rattachables à une tentative et une opération, contrôlées avant rejeu. Les archives conservent ces repères minimaux et les règlements antérieurs.
- Banc MySQL : deux processus portant des missions distinctes et un portefeuille commun de 5 crédits ne réservent qu’une fois les 5 crédits. Les scénarios de mandat commun et de restitution concurrente restent présents. Huit contrôles de soldes persistés remplacent les cinq précédents.

Preuves : `scripts/qa-mission-credits.php`, `scripts/qa-mission-wallet.php`, `scripts/qa-mission-wallet-worker.php`, `var/reports/agents-api-mysql-tests.txt`. Le rapport `agents-api-settlement-reproduction.txt` conserve la panne initiale. Les coûts sont simulés.

Reste : compléter les courses croisées entre extension, annulation, règlement et renouvellement, ainsi que les parcours complets sur MySQL. Ces combinaisons ne sont pas démontrées par le seul test du portefeuille partagé.

## 2. Privacy et conservation

- Politiques de conservation publiées, versionnées et immuables, avec formulaire plateforme/offre/espace. Les contradictions et modifications incompatibles avec les contraintes sont refusées.
- Adoption explicite d’une politique sur des ressources anciennes : les durées déjà connues sont conservées ; les tâches bloquées peuvent reprendre. Lorsque l’offre historique est inconnue, sa sélection doit être justifiée.
- Échéance autonome des archives comptables après disparition de la mission. Une durée inconnue bloque la tâche ; un blocage Privacy empêche la suppression. Le registre Billing reste distinct.
- Indexation des auteurs des enregistrements enfants ; effacement des justifications personnelles des corrections, y compris après anonymisation de leur propriétaire lors de l’archivage.
- Suppression des documents et fichiers avec référence persistante des objets restant à retirer du stockage. Une panne de stockage après retrait de la ligne fichier est reprise, sans perdre la référence de suppression.

Preuves : `RetentionPoliciesTest`, `MissionRetentionTest`, `DocumentCleanupRecoveryTest`, `PrivacyErasureTest`. Les politiques commerciales restent non définies tant qu’elles ne sont pas publiées. Aucun nombre de jours légal ou commercial n’est supposé.

Reste : revue exhaustive des métadonnées et contributeurs disponibles, collecte des anciens objets orphelins sans référence récupérable, et courses réelles de suppression/réutilisation de fichiers. Le formulaire de politiques doit encore recevoir son parcours navigateur dédié.

## 3. Conversation et fichiers

- Prévisualisation d’un extrait par les lecteurs documentaires existants, puis confirmation explicite dans le composeur. L’extrait est un choix de plage associé à l’empreinte du texte original, pas une nouvelle source publique.
- Les droits du document d’origine restent applicables. Un changement du document invalide l’extrait. Le fichier joint utilise la sélection ; les outils peuvent toujours accéder au document original autorisé, ce qui est indiqué dans l’interface.
- Limites affichées : 50 000 caractères par extrait et lecture locale de fichiers jusqu’à 50 Mo. Les formats sans texte exploitable, les images et les fichiers dépassant cette limite nécessitent une version ou un extrait préparé dans l’éditeur de l’utilisateur. Aucun découpage ne crée automatiquement plusieurs missions payantes.
- Route privée sans cache ; sélection conservée dans la préparation/mission serveur. Le test authentifié vérifie import, prévisualisation, confirmation et retour du focus au composeur.

Reste : découpage guidé en plusieurs parties, progression et interruptions de grands transferts, présentation complète des résultats de sous-agents, et extension de la couverture authentifiée mobile/clavier/révocation.

## 4. Administration et connexions

- Formulaire de délégation Microsoft avec liaison SharePoint, bénéficiaires, actions et échéance. Le catalogue de sources propose les liaisons accessibles via délégation ; changer de compte remplace la sélection précédente de cette liaison.
- Filtrage des comptes Composio selon les actions présentes dans leur catalogue et les profils publiés. Les nouvelles délégations conservent modèle et identifiants d’actions ; une ancienne délégation sans ces repères exige un nouvel accord, et un changement d’action fournisseur ne bénéficie pas silencieusement de l’accord antérieur.
- Commandes de vault dans l’inspection opérateur : renouveler l’accès, révoquer ou supprimer, avec confirmation. Création et rattachement réutilisent le démarrage de tentative existant.
- Les commandes suspendent la passerelle et changent sa génération de jeton avant l’appel fournisseur. Une tâche durable attend les opérations incertaines, réessaie la rotation avec le même jeton et traite une suppression déjà réalisée comme telle. Révocation/suppression de l’accès courant demandent aussi l’arrêt de mission. Les secrets ne sont pas retournés à l’administration.

Contrat revérifié : [vaults](https://developers.openai.com/api/docs/guides/agents-api/tools/vaults) et [rotation](https://developers.openai.com/api/reference/python/resources/beta/subresources/agents/subresources/vaults/subresources/credentials/methods/update). Supprimer un vault ne révoque pas le jeton auprès de la passerelle et n’arrête pas une session : ces contrôles sont locaux. Le test `VaultOperationsTest` simule une réponse perdue et une suppression retournant 404 ; il ne qualifie pas la prise en compte réelle d’une rotation par une session OpenAI active.

Reste : catalogue réutilisable versionné environnements/skills/plugins/dépendances, couverture authentifiée des délégations et vaults, affichage plus précis du compte Microsoft utilisé et reprise opérateur des créations fournisseur d’issue inconnue.

## 5. Exploitation et vérification

Le dispatcher traite désormais aussi les opérations de vault. Les changements ci-dessus n’achèvent pas les tests intégrés de provenance SharePoint, les courses des notifications, les seuils/alertes OTLP, la sauvegarde/restauration MySQL ou le stockage S3 isolé.

Les rapports de la dernière campagne sont dans `var/reports/agents-api-*.txt`. Le manifeste `agents-api-code-state.json` identifie l’état des fichiers à sa génération. Consulter le suivi de clôture pour les résultats et leurs limites ; un passage antérieur ne valide pas une modification ultérieure.

**La production reste désactivée.** Terminer les développements et contrôles locaux encore listés avant de demander les accès VPS et le budget des essais réels.
