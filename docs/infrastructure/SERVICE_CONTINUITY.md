# Continuité par service critique

Que se passe-t-il quand un service externe tombe, et comment continuer
(US-132). Les comportements décrits sont ceux du code au 30/09/2026 ; la
liste complète des fournisseurs est dans
[EXTERNAL-SUPPLIERS.md](../developer/EXTERNAL-SUPPLIERS.md).

**Statut : partie technique rédigée ; décisions de l'acquéreur attendues.**
Les délais de remplacement acceptables, le choix des fournisseurs de
secours et les contrats associés ne sont pas fixés ici.

Documents liés : [plan de reprise](DISASTER_RECOVERY.md),
[haute disponibilité](HIGH_AVAILABILITY.md).

## 1. Règle générale

| Fait | Conséquence |
| --- | --- |
| Aucun repli automatique d'un fournisseur vers un autre n'existe | tout repli est une action d'un administrateur |
| Les clés sont dans l'administration, pas dans le déploiement | changer de fournisseur ne demande pas de redéployer, si le fournisseur de secours est déjà pris en charge |
| Le délai d'attente des appels est de 600 secondes | un fournisseur qui ne répond pas bloque la requête longtemps avant l'échec |
| Une génération en échec rend les crédits réservés | pas de facturation d'un service non rendu |

Trois niveaux d'effort pour remplacer un fournisseur :

| Niveau | Action | Ordre de grandeur |
| --- | --- | --- |
| A. Réglage | saisir une clé, affecter d'autres modèles aux plans, activer une autre passerelle | une intervention dans l'administration, si un compte existe chez le fournisseur de secours |
| B. Migration | changer d'hôte ou de bucket avec déplacement de données | une opération planifiée |
| C. Développement | écrire l'intégration d'un fournisseur non pris en charge | un chantier à estimer |

Le niveau A suppose un compte déjà ouvert et une clé déjà disponible chez
le fournisseur de secours. Sans cela, le délai réel est celui de
l'ouverture du compte.

## 2. Modèles de langage

| | |
| --- | --- |
| Rôle | chat, rédaction, titres, outils : cœur du produit |
| Comportement si le fournisseur tombe | le message reçoit « La génération a échoué. Veuillez réessayer. » ; l'erreur est journalisée ; les crédits non consommés sont rendus |
| Ce qui continue | connexion, historique, bibliothèque, fichiers, modèles des autres fournisseurs |
| Repli | niveau A : affecter aux plans des modèles d'un autre fournisseur déjà configuré, parmi OpenAI, Anthropic, xAI, Cohere, un serveur compatible OpenAI |
| Limite | les titres des conversations sans abonnement utilisent un modèle OpenAI fixe ; leur échec n'est pas bloquant |
| Clés d'espace | un espace qui utilise sa propre clé OpenAI ou Anthropic ne bascule pas sur la clé de la plateforme |

Dépendances sans repli, toutes chez OpenAI :

| Fonction | Conséquence d'une panne d'OpenAI | Remplacement |
| --- | --- | --- |
| Transcription de la parole | dictée et transcription arrêtées | niveau C |
| Modération | contrôle des contenus arrêté | niveau C |
| Embeddings | recherche dans les documents et bases de connaissance arrêtée, sauf Ollama | niveau C, et nouvelle indexation des documents |

## 3. Image, vidéo et musique

| | |
| --- | --- |
| Rôle | studio visuel, génération d'images et de vidéos |
| Comportement si le fournisseur tombe | la génération reste en attente, puis passe en échec au bout d'une heure ; crédits rendus |
| Ce qui continue | tout le reste du produit |
| Repli | niveau A pour l'image : autres fournisseurs d'image ; partiel pour la vidéo : FalAI, Luma, xAI, OpenAI |
| Limite | FalAI porte la majorité des modèles du studio ; un modèle sans équivalent ailleurs relève du niveau C |
| Dépendance aux gardes | sans `SECURITY_PROVIDER_REMOTE_ASSETS_ENABLED`, aucun média de FalAI, Luma, xAI ou AI/ML API n'est récupéré |

## 4. Voix

| | |
| --- | --- |
| Rôle | synthèse vocale, clonage et isolation de voix |
| Comportement si le fournisseur tombe | la génération échoue ; les crédits ne sont consommés qu'en cas de succès |
| Repli | niveau A : cinq fournisseurs de synthèse, OpenAI, ElevenLabs, Speechify, Google, Azure |
| Limite | une voix appartient à un fournisseur : changer de fournisseur change la voix ; les voix clonées chez Speechify ne se transfèrent pas ; l'isolation de voix n'existe que chez ElevenLabs |

## 5. Paiement

| | |
| --- | --- |
| Rôle | achats et abonnements |
| Comportement si le prestataire tombe | le paiement est refusé avec un message ; aucun abonnement n'est créé |
| Ce qui continue | l'usage du produit par les comptes existants ; les abonnements en cours restent actifs localement |
| Renouvellements | ils sont encaissés par le prestataire. L'application ne reçoit que les annulations par webhook : pendant une panne, elle ne sait pas qu'un renouvellement a échoué |
| Repli | niveau A pour les nouveaux achats : activer une autre passerelle, parmi Stripe, PayPal, Paystack |
| Limite | un abonnement existant ne migre pas d'un prestataire à l'autre ; les moyens de paiement enregistrés restent chez le prestataire d'origine |
| Après la panne | rapprocher les encaissements avec le prestataire : un webhook perdu n'est pas rejoué par l'application |

## 6. Courriel

| | |
| --- | --- |
| Rôle | réinitialisation de mot de passe, vérification d'adresse, invitations, exports |
| Comportement si le serveur SMTP tombe | l'envoi est retenté trois fois, puis **échoue explicitement** (C2-37) : l'opération qui dépend du courriel est refusée à l'utilisateur, une alerte `email_delivery_failed` de niveau critique est journalisée dans `var/log/error-*.log` ; rien n'est mis en file |
| Conséquence | un utilisateur qui a perdu son mot de passe voit sa demande échouer et peut réessayer ; avec la vérification stricte des adresses, les nouveaux inscrits sont bloqués ; le message de bienvenue, non critique, est abandonné sans bloquer l'inscription |
| Piège de configuration | sans transport `smtp` configuré, les courriels sont **abandonnés sans erreur** |
| Repli | niveau A : saisir un autre serveur SMTP dans l'administration ; l'enregistrement teste la connexion |
| Limite | les courriels perdus pendant la panne ne sont pas renvoyés |
| Prérequis hors application | enregistrements SPF, DKIM et DMARC du domaine chez le nouveau prestataire |

## 7. Anti-robot

| | |
| --- | --- |
| Rôle | protège connexion, inscription, récupération de mot de passe |
| Comportement si Google reCAPTCHA tombe | **connexion et inscription refusées** : le contrôle échoue fermé |
| Repli | désactiver le captcha dans l'administration ; les limites de débit en base continuent de protéger la connexion |
| Limite | désactiver demande une session d'administrateur déjà ouverte, ou une modification directe de l'option en base |

## 8. Connexion par un compte externe

| | |
| --- | --- |
| Comportement si Google, LinkedIn ou GitHub tombe | cette connexion échoue |
| Repli | connexion par mot de passe, si le compte en a un ; sinon récupération de mot de passe, qui dépend du courriel |

## 9. Recherche web

| | |
| --- | --- |
| Comportement si Firecrawl tombe | l'outil renvoie l'erreur au modèle, qui répond sans le web ; la veille web et l'import web des dossiers s'arrêtent |
| Repli | partiel, niveau A : la recherche Google par Serper ; niveau C pour la lecture et l'exploration de sites |

## 10. Stockage des fichiers

Stockage objet S3 reporté après l'ouverture du 28/10 dans la version
fusionnée (branche `fusion/v51`, stockage local seulement).

| | |
| --- | --- |
| Comportement si le stockage objet tombe | fichiers inaccessibles ; `/health/ready` en échec |
| Repli | aucun immédiat ; niveau B : migration vers un autre bucket, procédure de [STORAGE.md](STORAGE.md) |
| Protection | sauvegardes, avec copie dans le bucket hors site ; le versionnement n'est plus exigé depuis C2-07, [BACKUP.md](BACKUP.md) |

## 11. Services sans effet bloquant

| Service | Comportement en cas de panne |
| --- | --- |
| freeipapi | erreur ignorée ; le pays n'est pas renseigné à l'inscription |
| currencyapi | le montant n'est pas converti : à surveiller si plusieurs devises sont vendues |
| Loops | synchronisation des contacts interrompue, sans effet sur le produit |
| Polices Google, Gravatar, drapeaux | affichage dégradé |

## 12. Défauts relevés qui aggravent une panne

Constatés à la lecture du code, non corrigés.

| Défaut | Effet |
| --- | --- |
| Courriel perdu pendant la panne, sans file d'attente | l'utilisateur doit refaire sa demande une fois le serveur rétabli ; l'alerte `email_delivery_failed` reste à brancher sur la supervision |
| Délai d'attente de 600 secondes | un fournisseur muet occupe un processus dix minutes |
| Pas de repli automatique entre fournisseurs | chaque panne demande une intervention |
| Captcha fermé en cas de panne de Google | une panne d'un tiers bloque l'entrée dans le produit |
| Appel de géolocalisation à chaque inscription, sans réglage | dépendance et transfert de données non désactivables |
| Renouvellements échoués non connus de l'application | écart possible entre abonnements actifs et encaissements |

## 13. Décisions attendues

| Décision | Décideur |
| --- | --- |
| Délai de remplacement acceptable par service | acquéreur |
| Fournisseur de secours à tenir prêt pour chaque service critique : compte ouvert, clé disponible | acquéreur |
| Traiter ou non les défauts du paragraphe 12 | acquéreur et développement |
| Surveillance des fournisseurs et canal d'alerte | acquéreur et exploitation |
