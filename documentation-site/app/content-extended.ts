import type { Guide } from "./content";

export const extendedGuides: Guide[] = [
  {
    slug: "branding-site-public-pwa",
    group: "administrer",
    number: "00",
    title: "Marque, site public et PWA",
    lead: "Adapter l’identité publique d’Avatawork, ses pages marketing et son installation PWA sans fragiliser les mises à jour.",
    readingTime: "13 min",
    keywords: ["branding", "logo", "favicon", "landing page", "pwa", "theme", "seo", "scripts"],
    sections: [
      {
        title: "Identité de l’instance",
        blocks: [
          { type: "table", headers: ["Élément", "Recommandation"], rows: [
            ["Nom et domaine", "Employer le nom commercial définitif et le domaine canonique HTTPS"],
            ["Logos", "Prévoir variantes claire et sombre, avec marges et contraste contrôlés"],
            ["Favicon", "Fournir une icône carrée lisible aux petites tailles"],
            ["Couleurs", "Tester contraste, focus, erreurs, succès et états désactivés"],
            ["Métadonnées", "Renseigner titre, description et image de partage sans information privée"],
          ] },
          { type: "callout", kind: "info", title: "Prévisualiser les deux thèmes", text: "Un logo correct en mode clair peut devenir illisible en mode sombre. Vérifiez aussi l’écran de connexion, les e-mails et les pages publiques qui ne partagent pas toujours le même fond." },
        ],
      },
      {
        title: "Pages publiques et contenu légal",
        blocks: [
          { type: "list", items: [
            "Définir la page d’accueil publique et les appels à l’action vers inscription ou connexion.",
            "Publier des conditions d’utilisation, une politique de confidentialité et, si nécessaire, une politique de remboursement.",
            "Configurer le lien de tarification détaillée vers une page contrôlée par l’opérateur.",
            "Vérifier les pages d’erreur, de maintenance et de confirmation d’e-mail sans session active.",
            "Retirer les contenus de démonstration avant l’ouverture au public.",
          ] },
          { type: "callout", kind: "warning", title: "Les politiques ne sont pas décoratives", text: "Le texte publié doit correspondre à la rétention, aux sous-traitants, aux modalités de paiement et à l’effacement réellement opérés par votre instance." },
        ],
      },
      {
        title: "Application web installable",
        blocks: [
          { type: "steps", items: [
            { title: "Préparer les icônes", text: "Fournir des images carrées propres, y compris une variante adaptée au masque du système." },
            { title: "Renseigner le manifeste", text: "Nom, nom court, couleur de thème, couleur de fond et mode d’affichage doivent représenter Avatawork." },
            { title: "Servir en HTTPS", text: "L’installation et les capacités modernes du navigateur exigent un contexte sécurisé." },
            { title: "Tester l’installation", text: "Contrôler Chrome/Edge desktop, Android et le comportement ajouté à l’écran d’accueil." },
            { title: "Tester les mises à jour", text: "Une nouvelle version ne doit pas conserver indéfiniment un ancien manifest ou des assets obsolètes." },
          ] },
        ],
      },
      {
        title: "Scripts, analytics et consentement",
        blocks: [
          { type: "paragraph", text: "Les scripts personnalisés, pixels et outils d’analyse s’exécutent dans le navigateur de l’utilisateur. Leur ajout élargit la surface de confiance et peut affecter performance, confidentialité et politique CSP." },
          { type: "list", items: [
            "Documenter le propriétaire, la finalité et les données envoyées par chaque script.",
            "Charger l’outil seulement sur les pages nécessaires et après consentement lorsque requis.",
            "Ne jamais transmettre prompt, document, adresse e-mail ou identifiant de workspace dans une URL analytics.",
            "Tester le site avec le script bloqué : l’application métier doit rester fonctionnelle.",
            "Retirer les intégrations inutilisées au lieu de conserver des clés et domaines historiques.",
          ] },
          { type: "callout", kind: "danger", title: "Code administrateur = code privilégié", text: "Un script injecté peut lire le DOM, intercepter les interactions et modifier l’interface. Réservez cette configuration à un nombre minimal d’administrateurs de confiance." },
        ],
      },
    ],
  },
  {
    slug: "comptes-oauth-captcha",
    group: "administrer",
    number: "00",
    title: "Comptes, OAuth et CAPTCHA",
    lead: "Configurer l’inscription, la vérification, les fournisseurs d’identité et les protections anti-abus avec des parcours de récupération sûrs.",
    readingTime: "15 min",
    keywords: ["account", "signup", "password", "oauth", "google", "github", "linkedin", "captcha", "recovery"],
    sections: [
      {
        title: "Cycle de vie du compte",
        blocks: [
          { type: "steps", items: [
            { title: "Inscription", text: "Appliquer la politique d’ouverture du site, la longueur minimale du mot de passe et le rate limiting." },
            { title: "Vérification", text: "Envoyer un lien temporaire vers le domaine canonique et ne rendre le compte actif que selon la politique choisie." },
            { title: "Première connexion", text: "Créer ou rattacher le workspace initial sans contourner les limites et invitations existantes." },
            { title: "Gestion de session", text: "Utiliser des cookies HttpOnly/SameSite, des JWT expirants et une version de session révocable." },
            { title: "Suppression", text: "Exiger une confirmation forte puis appliquer la politique d’effacement et de conservation légale." },
          ] },
        ],
      },
      {
        title: "Paramètres de mot de passe et récupération",
        blocks: [
          { type: "list", items: [
            "Imposer la longueur minimale prévue par l’interface et le domaine, côté serveur également.",
            "Répondre de manière identique lorsque l’adresse existe ou non.",
            "Limiter les demandes par identité pseudonymisée et par IP de confiance.",
            "Faire expirer le lien, le rendre à usage unique et révoquer les anciennes sessions après succès.",
            "Ne jamais placer le jeton complet dans les logs, événements analytics ou outils de support.",
          ] },
          { type: "callout", kind: "danger", title: "Domaine canonique", text: "Les e-mails de récupération doivent pointer vers le domaine configuré et autorisé. Une valeur issue d’un en-tête Host non fiable ouvre la voie à des liens détournés." },
        ],
      },
      {
        title: "Google, GitHub et LinkedIn",
        blocks: [
          { type: "table", headers: ["Fournisseur", "Départ", "Retour"], rows: [
            ["Google", "/oauth/start/google", "/auth/google"],
            ["GitHub", "/oauth/start/github", "/auth/github"],
            ["LinkedIn", "/oauth/start/linkedin", "/auth/linkedin"],
          ] },
          { type: "list", items: [
            "Créer une application distincte pour local, staging et production.",
            "Déclarer exactement le callback HTTPS du domaine concerné.",
            "Limiter les scopes aux données réellement nécessaires.",
            "Conserver client secret et credentials hors du dépôt.",
            "Vérifier state, nonce, expiration, usage unique et hôte de redirection finale.",
          ] },
          { type: "callout", kind: "warning", title: "Facebook n’est pas une intégration active", text: "Une présence historique dans l’interface ou une option ne prouve pas que le contrat de vérification d’e-mail est satisfait. Ne l’activez pas en ajoutant seulement des identifiants." },
        ],
      },
      {
        title: "CAPTCHA et rate limiting",
        blocks: [
          { type: "paragraph", text: "CAPTCHA réduit certaines automatisations mais ne remplace pas le rate limiting persistant, les délais progressifs et la surveillance des abus. Testez les flux d’inscription, connexion et récupération avec succès, refus, expiration et indisponibilité du fournisseur." },
          { type: "table", headers: ["Contrôle", "À vérifier"], rows: [
            ["Clé de site", "Correspond au domaine et à l’environnement"],
            ["Clé secrète", "Stockée comme secret et jamais envoyée au navigateur"],
            ["Échec fournisseur", "Comportement explicite, sans bypass silencieux"],
            ["Accessibilité", "Alternative ou parcours support pour les utilisateurs bloqués"],
            ["Limites", "Seuils différenciés par opération coûteuse ou sensible"],
          ] },
        ],
      },
    ],
  },
  {
    slug: "smtp-modeles-emails",
    group: "administrer",
    number: "00",
    title: "SMTP et modèles d’e-mails",
    lead: "Rendre les messages transactionnels délivrables, localisés et sûrs, de la vérification de compte aux invitations et alertes.",
    readingTime: "14 min",
    keywords: ["smtp", "mailer", "email", "templates", "twig", "verification", "invitation", "deliverability"],
    sections: [
      {
        title: "Configurer le transport",
        blocks: [
          { type: "table", headers: ["Réglage", "Contrôle"], rows: [
            ["Hôte et port", "Utiliser les valeurs exactes du fournisseur et vérifier le pare-feu sortant"],
            ["Chiffrement", "TLS explicite ou implicite selon le port, certificat valide"],
            ["Authentification", "Compte dédié, secret stocké dans les options protégées"],
            ["Expéditeur", "Adresse autorisée par le domaine et nom cohérent avec Avatawork"],
            ["Réponse", "Adresse surveillée si l’utilisateur peut légitimement répondre"],
          ] },
          { type: "callout", kind: "info", title: "Tester hors production", text: "Utilisez une boîte de capture ou un domaine de test pour vérifier le contenu sans envoyer de récupération de compte ou d’invitation à de vrais utilisateurs." },
        ],
      },
      {
        title: "Catalogue livré",
        blocks: [
          { type: "list", items: [
            "layout.twig : enveloppe HTML commune.",
            "welcome.twig, verify-email.twig et password-reset.twig : cycle du compte.",
            "workspace-invitation.twig : invitation à un espace de travail.",
            "export.twig : disponibilité d’un export.",
            "client-presentation-*.twig : partage, revue et reçus de présentation.",
            "blog-*.twig, coach-daily.twig, watch-alert.twig et watch-digest.twig : publications et notifications métier.",
          ] },
          { type: "paragraph", text: "Les modèles racine se trouvent dans resources/emails. Un répertoire de langue peut surcharger les modèles concernés ; en l’absence de surcharge complète, le chargeur conserve le fallback racine." },
        ],
      },
      {
        title: "Modifier un modèle Twig",
        blocks: [
          { type: "steps", items: [
            { title: "Copier le bon modèle", text: "Partir du modèle Avatawork correspondant et conserver les variables attendues." },
            { title: "Écrire pour l’e-mail", text: "Utiliser une structure simple, des styles compatibles et un texte alternatif aux images." },
            { title: "Protéger les URLs", text: "Construire les liens depuis le domaine canonique et ne jamais afficher le jeton ailleurs que dans href." },
            { title: "Tester les variables manquantes", text: "Le rendu doit rester compréhensible sans valeur optionnelle." },
            { title: "Vider le cache puis envoyer", text: "Recompiler/réchauffer les templates et envoyer un exemplaire réel dans chaque langue." },
          ] },
        ],
      },
      {
        title: "Délivrabilité et diagnostic",
        blocks: [
          { type: "list", items: [
            "Configurer SPF, DKIM et DMARC pour le domaine d’envoi.",
            "Vérifier From, Reply-To, Message-ID, encodage UTF-8 et liens absolus.",
            "Suivre refus et bounces sans journaliser le contenu sensible des messages.",
            "Tester au moins un client web, mobile et desktop.",
            "Éviter les pièces jointes lourdes : préférer un téléchargement authentifié et expirant.",
          ] },
          { type: "callout", kind: "warning", title: "Succès SMTP ≠ arrivée en boîte", text: "Une connexion acceptée prouve seulement que le serveur a reçu le message. Contrôlez authentification de domaine, réputation, spam et rendu côté destinataire." },
        ],
      },
    ],
  },
  {
    slug: "plans-abonnements-usage",
    group: "administrer",
    number: "00",
    title: "Plans, abonnements et modes d’usage",
    lead: "Construire une offre cohérente, comprendre les snapshots et choisir entre consommation libre et facturation par session.",
    readingTime: "16 min",
    keywords: ["plans", "snapshots", "subscriptions", "session billing", "unpaced", "trial", "lifetime", "add-on"],
    sections: [
      {
        title: "Plan, snapshot et abonnement",
        blocks: [
          { type: "table", headers: ["Objet", "Fonction"], rows: [
            ["Plan", "Offre actuellement visible et commercialisable"],
            ["Snapshot", "Copie immuable des droits et prix au moment de la souscription"],
            ["Abonnement", "Droit actif d’un workspace sur un snapshot et une période"],
            ["Commande", "Trace du paiement et de son état de traitement"],
            ["Add-on", "Complément de crédits ou de capacité sans remplacer le plan principal"],
          ] },
          { type: "callout", kind: "warning", title: "Modifier un plan ne modifie pas tout", text: "Les abonnements existants restent liés à leur snapshot. Une action explicite de mise à jour des snapshots doit être décidée, annoncée et testée avant d’altérer des droits déjà souscrits." },
        ],
      },
      {
        title: "Types d’offres",
        blocks: [
          { type: "cards", items: [
            { title: "Mensuel", text: "Renouvellement et quotas sur une période mensuelle.", accent: "info" },
            { title: "Annuel", text: "Engagement long avec cycle et prix distincts.", accent: "success" },
            { title: "À vie", text: "Droit sans renouvellement périodique ; les limites doivent rester soutenables.", accent: "warning" },
            { title: "Essai", text: "Accès limité dans le temps, avec règles explicites à l’expiration." },
          ] },
          { type: "list", items: [
            "Définir un plan de repli pour les workspaces sans abonnement actif.",
            "Décider si l’inscription attribue automatiquement un essai ou un plan gratuit.",
            "Limiter modèles, assistants, presets, stockage et fonctionnalités de manière cohérente.",
            "Tester upgrade, downgrade, annulation, expiration et échec de renouvellement.",
          ] },
        ],
      },
      {
        title: "Mode non cadencé",
        blocks: [
          { type: "paragraph", text: "En mode non cadencé, chaque opération débite les crédits selon l’unité et le ratio du modèle : tokens, image, seconde audio, vidéo ou coût fixe. L’utilisateur peut consommer son allocation au rythme qu’il choisit jusqu’à épuisement ou jusqu’aux limites configurées." },
          { type: "list", items: [
            "Afficher une estimation avant les générations coûteuses.",
            "Réserver puis ajuster les crédits lorsque le coût réel n’est connu qu’après exécution.",
            "Rendre les retries idempotents pour éviter les doubles débits.",
            "Définir le comportement de dépassement : refus, solde négatif borné ou achat complémentaire.",
          ] },
        ],
      },
      {
        title: "Mode session",
        blocks: [
          { type: "paragraph", text: "Le mode session regroupe l’usage dans une fenêtre d’une durée configurée, généralement comprise entre 1 et 24 heures. La capacité disponible par session est dérivée de l’allocation mensuelle et de cette durée." },
          { type: "code", label: "Calcul de référence", code: "crédits_session = floor(crédits_mensuels × heures_session / (30 × 24))" },
          { type: "list", items: [
            "Choisir une durée compréhensible pour l’activité réelle des utilisateurs.",
            "Afficher clairement la fenêtre, le montant ou l’équivalent monétaire et le prochain renouvellement.",
            "Définir l’ordre de consommation entre session, add-ons et éventuels crédits reportés.",
            "Tester le passage de frontière de session avec requêtes simultanées.",
          ] },
          { type: "callout", kind: "info", title: "BYOK reste gouverné", text: "Une clé fournisseur appartenant au workspace ne supprime pas les droits fonctionnels, limites de plan ou règles de session appliqués par Avatawork." },
        ],
      },
      {
        title: "Matrice de validation",
        blocks: [
          { type: "table", headers: ["Scénario", "Résultat attendu"], rows: [
            ["Nouvel abonnement", "Snapshot correct, droits actifs, workspace exact"],
            ["Webhook rejoué", "Aucun double crédit ni second abonnement"],
            ["Paiement invalide", "Aucun droit accordé avant validation complète"],
            ["Changement de mode", "Affichage, compteurs et politique cohérents après bascule"],
            ["Annulation", "Accès maintenu ou retiré selon la date contractuelle"],
            ["Add-on", "Crédits disponibles dans le bon ordre et sur le bon workspace"],
          ] },
        ],
      },
    ],
  },
  {
    slug: "securite-confidentialite-donnees",
    group: "administrer",
    number: "00",
    title: "Sécurité, confidentialité et données",
    lead: "Appliquer les gardes d’Avatawork, protéger les secrets et organiser l’effacement sans confondre chiffrement, sauvegarde et rétention.",
    readingTime: "18 min",
    keywords: ["security", "privacy", "retention", "erasure", "byok", "hmac", "secrets", "audit", "uploads"],
    sections: [
      {
        title: "Démarrage fermé en production",
        blocks: [
          { type: "list", items: [
            "ENVIRONMENT=prod, DEBUG=false et CACHE=true.",
            "JWT_TOKEN aléatoire d’au moins 32 caractères.",
            "Trousseau HMAC d’audit valide et version active positive.",
            "Provider KEK BYOK disponible, trousseau valide et extension sodium chargée.",
            "Capacités risquées maintenues désactivées tant que leurs contrôles opérationnels ne sont pas prouvés.",
          ] },
          { type: "callout", kind: "danger", title: "Ne pas supprimer une garde", text: "Si la production refuse de démarrer, corrigez la configuration ou le contrôle manquant. Contourner la garde transforme une erreur visible en exposition silencieuse." },
        ],
      },
      {
        title: "Trois familles de secrets",
        blocks: [
          { type: "table", headers: ["Secret", "Usage", "Rotation"], rows: [
            ["JWT", "Signature des sessions", "Invalide les sessions existantes"],
            ["HMAC audit", "Chaîne d’intégrité du journal", "Conserver les anciennes versions pour vérifier l’historique"],
            ["KEK BYOK", "Enveloppe les clés fournisseurs", "Ré-envelopper avant retrait d’une ancienne version"],
          ] },
          { type: "callout", kind: "warning", title: "Jamais la même clé", text: "Ces secrets ont des responsabilités et cycles de rotation différents. Générer une matière indépendante pour chacun et la conserver dans un secret manager." },
        ],
      },
      {
        title: "Isolation et autorisation",
        blocks: [
          { type: "paragraph", text: "Un identifiant UUID, un lien interne ou un header X-Workspace-Id n’accorde aucun droit. Toute opération doit relier identité authentifiée, workspace autorisé, ressource appartenant à ce périmètre et action permise par le rôle ou l’ownership." },
          { type: "list", items: [
            "Tester le propriétaire, chaque rôle membre et un utilisateur d’un autre workspace.",
            "Tester les ressources inexistantes, supprimées, partagées puis révoquées.",
            "Appliquer les mêmes contrôles aux exports, recherches, fichiers, embeddings et jobs asynchrones.",
            "Ne pas supposer qu’un administrateur contourne automatiquement toutes les règles métier.",
          ] },
        ],
      },
      {
        title: "Uploads et URLs externes",
        blocks: [
          { type: "list", items: [
            "Limiter taille, extension autorisée et nombre de fichiers avant traitement.",
            "Détecter le MIME depuis le contenu et comparer avec les formats réellement décodables.",
            "Stocker les originaux privés hors document root avec un nom généré.",
            "Refuser chemins, archives et métadonnées capables d’échapper au répertoire prévu.",
            "Pour une URL, bloquer réseaux privés/réservés, ports non autorisés et redirections réévaluées.",
          ] },
          { type: "callout", kind: "danger", title: "Un fichier image peut être hostile", text: "Le nom, le Content-Type du navigateur et l’extension ne prouvent rien. La validation, le décodage et le stockage doivent tous rester défensifs." },
        ],
      },
      {
        title: "Effacement et conservation",
        blocks: [
          { type: "steps", items: [
            { title: "Recevoir la demande", text: "Authentifier la personne et enregistrer une demande traçable sans exposer les données visées." },
            { title: "Évaluer les obligations", text: "Identifier conservation légale, litige, facturation et données détenues par des sous-traitants." },
            { title: "Exécuter en dry-run", text: "Produire le périmètre, les blocages et les actions sans suppression irréversible." },
            { title: "Autoriser", text: "Exiger le flag, la version de politique et l’attestation externe prévus par Avatawork." },
            { title: "Prouver", text: "Conserver uniquement une preuve minimale de l’opération et couvrir sauvegardes, logs et fournisseurs." },
          ] },
        ],
      },
    ],
  },
  {
    slug: "serveurs-proxy-streaming",
    group: "exploiter",
    number: "00",
    title: "Apache, Nginx, proxy et streaming",
    lead: "Servir Avatawork depuis public/, préserver les en-têtes d’authentification et empêcher le buffering de casser les réponses diffusées.",
    readingTime: "17 min",
    keywords: ["apache", "nginx", "php-fpm", "reverse proxy", "streaming", "sse", "gzip", "brotli", "cache-control"],
    sections: [
      {
        title: "Règle fondamentale du document root",
        blocks: [
          { type: "callout", kind: "danger", title: "Exposer uniquement public/", text: "Le domaine ne doit jamais servir la racine du dépôt, .env, vendor, var/private, migrations ou fichiers de configuration. Les chemins applicatifs inexistants sont envoyés vers public/index.php." },
          { type: "list", items: [
            "Conserver les assets Vite hashés sous public/ avec cache immuable.",
            "Laisser le HTML et les réponses authentifiées revalidables ou privées.",
            "Transmettre Authorization au runtime PHP.",
            "Refuser l’exécution PHP dans les répertoires d’uploads et de fichiers générés.",
          ] },
        ],
      },
      {
        title: "VirtualHost Apache minimal",
        blocks: [
          { type: "code", label: "Apache", code: "<VirtualHost *:443>\n  ServerName app.example.com\n  DocumentRoot /srv/avatawork/public\n\n  <Directory /srv/avatawork/public>\n    AllowOverride All\n    Require all granted\n  </Directory>\n\n  # TLS, HSTS et logs sont gérés par l’infrastructure.\n</VirtualHost>" },
          { type: "paragraph", text: "Le fichier .htaccess versionné fournit les règles applicatives. Autorisez son usage uniquement dans public/ et validez qu’une route profonde, un asset et un header Authorization atteignent tous le bon handler." },
        ],
      },
      {
        title: "Nginx et PHP-FPM",
        blocks: [
          { type: "code", label: "Nginx conceptuel", code: "root /srv/avatawork/public;\nindex index.php;\n\nlocation / {\n  try_files $uri $uri/ /index.php?$query_string;\n}\n\nlocation ~ \\.php$ {\n  include fastcgi_params;\n  fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;\n  fastcgi_param HTTP_AUTHORIZATION $http_authorization;\n  fastcgi_pass unix:/run/php/php-fpm.sock;\n}" },
          { type: "callout", kind: "warning", title: "Exemple à adapter", text: "La version PHP, le socket, les timeouts et la terminaison TLS appartiennent à votre infrastructure. Ne copiez pas une configuration sans vérifier propriétaire des fichiers, pool FPM et limites de requête." },
        ],
      },
      {
        title: "Streaming texte et événements",
        blocks: [
          { type: "paragraph", text: "Le Chat et certaines générations diffusent des fragments. Si PHP, FPM, Nginx, Apache, un CDN ou une compression tamponne la réponse, l’utilisateur reçoit tout à la fin et croit que l’application est bloquée." },
          { type: "list", items: [
            "Désactiver output_buffering et la compression zlib sur les routes de streaming.",
            "Désactiver proxy_buffering et fastcgi_buffering pour ces emplacements.",
            "Respecter X-Accel-Buffering: no lorsque la chaîne Nginx l’utilise.",
            "Prévoir des timeouts supérieurs à la durée maximale d’une génération autorisée.",
            "Tester directement l’application puis chaque couche proxy/CDN pour isoler le tampon fautif.",
          ] },
        ],
      },
      {
        title: "Compression et cache",
        blocks: [
          { type: "table", headers: ["Réponse", "Politique"], rows: [
            ["Assets Vite hashés", "public, max-age=31536000, immutable ; Brotli/gzip"],
            ["HTML public", "Revalidation selon stratégie de contenu"],
            ["HTML authentifié", "Privé, sans cache partagé"],
            ["API", "Politique explicite par ressource ; jamais de cache public par défaut"],
            ["Streaming", "Pas de buffering ni compression qui retarde les fragments"],
          ] },
        ],
      },
      {
        title: "Reverse proxy de confiance",
        blocks: [
          { type: "paragraph", text: "TRUSTED_PROXY_IPS contient uniquement les IP ou CIDR des proxies effectivement contrôlés. Si la liste est vide, Avatawork ne fait confiance à aucun Forwarded/X-Forwarded-For. Cela protège la détection HTTPS, les URLs absolues et les limites par IP contre des en-têtes forgés." },
        ],
      },
    ],
  },
  {
    slug: "cron-maintenance",
    group: "exploiter",
    number: "00",
    title: "Cron, workers et maintenance",
    lead: "Planifier les tâches d’arrière-plan, surveiller leur heartbeat et conserver des opérations idempotentes et observables.",
    readingTime: "15 min",
    keywords: ["cron", "scheduler", "workers", "maintenance", "temporal", "watch", "cleanup", "jobs"],
    sections: [
      {
        title: "Planifier cron.php",
        blocks: [
          { type: "code", label: "Crontab conceptuelle", code: "* * * * * cd /srv/avatawork && /usr/bin/php cron.php >> var/log/cron.log 2>&1" },
          { type: "list", items: [
            "Employer l’utilisateur runtime de l’application, pas root.",
            "Utiliser des chemins absolus pour PHP et le dépôt.",
            "Garantir l’écriture dans var/ sans rendre le code modifiable par le serveur web.",
            "Faire remonter code de sortie, durée, job exécuté et identifiant de corrélation.",
            "Éviter le chevauchement non contrôlé lorsqu’une exécution dure plus d’une minute.",
          ] },
        ],
      },
      {
        title: "Familles de tâches",
        blocks: [
          { type: "table", headers: ["Famille", "Exemples"], rows: [
            ["Hygiène", "Purge des limites expirées, temporaires et caches reconstruisibles"],
            ["Facturation", "Renouvellements, expirations, vérification d’états et notifications"],
            ["IA", "Suivi de jobs asynchrones, nettoyage d’entrées temporaires et compensation"],
            ["Contenu", "Publications planifiées, alertes, digests et exports"],
            ["Veille", "Planification, exécution de watches, heartbeat et reprise d’échecs"],
          ] },
        ],
      },
      {
        title: "Idempotence et reprise",
        blocks: [
          { type: "list", items: [
            "Attribuer une clé métier stable aux actions qui pourraient être rejouées.",
            "Verrouiller ou revendiquer un job avant l’appel externe.",
            "Distinguer pending, running, succeeded, failed et état de compensation.",
            "Définir une politique de retry bornée selon le type d’erreur.",
            "Ne jamais redébiter des crédits ou republier un contenu sur un simple retry technique.",
          ] },
          { type: "callout", kind: "danger", title: "Un cron peut s’exécuter deux fois", text: "Déploiement, retard ou bascule d’hôte peuvent provoquer des exécutions concurrentes. La sécurité financière et métier doit reposer sur l’idempotence, pas sur l’espoir d’un unique processus." },
        ],
      },
      {
        title: "Workers Temporal",
        blocks: [
          { type: "paragraph", text: "Temporal fait tourner les passages des Agents, sur la file des Missions. Les imports SharePoint n’y passent que pour les espaces de la liste pilote, sur une file à part ; sinon ils restent sur l’orchestrateur standard. Configurez adresse, namespace, file, nombre de workers et TLS selon l’environnement. Le heartbeat permet de distinguer une file momentanément calme d’un worker réellement indisponible." },
          { type: "code", label: "Variables principales", code: "AGENT_WORK_TASK_QUEUE=avatawork-missions-v1\nSHAREPOINT_IMPORT_ORCHESTRATOR=standard\nSHAREPOINT_TEMPORAL_PILOT_WORKSPACE_IDS=\nTEMPORAL_ADDRESS=127.0.0.1:7233\nTEMPORAL_NAMESPACE=default\nTEMPORAL_SHAREPOINT_TASK_QUEUE=avatawork-sharepoint-v1\nTEMPORAL_SHAREPOINT_ACTIVITY_WORKERS=4" },
        ],
      },
      {
        title: "Supervision minimale",
        blocks: [
          { type: "list", items: [
            "Dernière exécution réussie de cron et durée.",
            "Nombre de jobs en retard, en échec et en retry.",
            "Âge du dernier heartbeat de chaque worker requis.",
            "Échecs récurrents par fournisseur, sans payload ni secret.",
            "Croissance anormale des tables de jobs et du stockage temporaire.",
          ] },
        ],
      },
    ],
  },
  {
    slug: "base-fichiers-sauvegardes",
    group: "exploiter",
    number: "00",
    title: "Base de données, fichiers et sauvegardes",
    lead: "Exploiter MySQL ou SQLite, protéger les fichiers privés et construire une sauvegarde que l’on sait réellement restaurer.",
    readingTime: "17 min",
    keywords: ["mysql", "sqlite", "database", "files", "private storage", "backup", "restore", "migrations"],
    sections: [
      {
        title: "Choisir le driver",
        blocks: [
          { type: "cards", items: [
            { title: "MySQL", text: "Chemin recommandé pour la production multi-utilisateur et les opérations courantes.", accent: "success" },
            { title: "SQLite", text: "Adapté au développement, aux tests et à une installation légère fraîche.", accent: "info" },
          ] },
          { type: "callout", kind: "warning", title: "Deux schémas supportés", text: "Toute évolution de données doit fournir une migration MySQL et SQLite cohérente. Une requête ou un type valide sur un driver peut échouer ou se comporter différemment sur l’autre." },
        ],
      },
      {
        title: "Contrôles base de données",
        blocks: [
          { type: "list", items: [
            "Créer un compte dédié à la base Avatawork, sans privilège global serveur.",
            "Utiliser utf8mb4 pour MySQL et vérifier fuseau/horodatages.",
            "Placer le fichier SQLite hors document root et protéger ses permissions.",
            "Exécuter migrations:status avant et après chaque release.",
            "Surveiller connexions, requêtes lentes, taille des tables et espace disque.",
          ] },
          { type: "code", label: "Contrôle de schéma", code: "php bin/console migrations:status\nphp bin/console migrations:up-to-date\nphp bin/console orm:validate-schema" },
        ],
      },
      {
        title: "Stockage privé",
        blocks: [
          { type: "paragraph", text: "Les originaux utilisateurs, exports et artefacts sensibles appartiennent au stockage privé, servi par une route qui réévalue l’autorisation. Les assets publics versionnés et les fichiers générés explicitement publics suivent une politique distincte." },
          { type: "list", items: [
            "Sauvegarder le contenu privé avec sa base de métadonnées.",
            "Tester upload, lecture, téléchargement, partage, révocation et suppression.",
            "Ne pas rendre public un bucket entier pour simplifier l’affichage d’un média.",
            "Rendre les URLs temporaires courtes et liées à une ressource autorisée.",
          ] },
        ],
      },
      {
        title: "Ce qu’une sauvegarde doit contenir",
        blocks: [
          { type: "table", headers: ["Élément", "Pourquoi"], rows: [
            ["Base", "Comptes, workspaces, contenus, options, crédits et états de jobs"],
            ["Fichiers privés", "Sources, pièces jointes, exports et médias non reconstruisibles"],
            ["Trousseaux", "Déchiffrement BYOK et vérification historique de l’audit"],
            ["Configuration infrastructure", "Proxy, cron, stockage et services nécessaires à la reprise"],
            ["Inventaire de release", "Commit, version, manifest et versions des extensions"],
          ] },
          { type: "callout", kind: "danger", title: "Sans clés, certaines données sont perdues", text: "Restaurer la base sans les anciennes KEK BYOK peut rendre les credentials fournisseurs indéchiffrables. Restaurer l’audit sans ses clés HMAC empêche de vérifier l’historique." },
        ],
      },
      {
        title: "Exercice de restauration",
        blocks: [
          { type: "steps", items: [
            { title: "Isoler", text: "Restaurer dans un environnement fermé, sans webhooks ni e-mails réels." },
            { title: "Réinstaller", text: "Déployer la release exacte et les mêmes versions d’extensions." },
            { title: "Restaurer", text: "Base, fichiers, configuration et trousseaux dans un ordre documenté." },
            { title: "Vérifier", text: "Migrations, audit, clés BYOK, téléchargements privés et parcours authentifiés." },
            { title: "Mesurer", text: "Comparer RPO/RTO obtenus aux objectifs et corriger la procédure." },
          ] },
        ],
      },
    ],
  },
  {
    slug: "supervision-incidents-reprise",
    group: "exploiter",
    number: "00",
    title: "Supervision, incidents et reprise",
    lead: "Détecter les pannes utiles, enquêter sans fuite de données et revenir à un service sain avec des preuves mesurables.",
    readingTime: "16 min",
    keywords: ["monitoring", "incident", "health", "logs", "performance", "rollback", "recovery", "runbook"],
    sections: [
      {
        title: "Signaux de santé",
        blocks: [
          { type: "table", headers: ["Signal", "Question"], rows: [
            ["Liveness", "Le processus répond-il sans dépendre de tous les services externes ?"],
            ["Readiness", "L’instance peut-elle réellement servir du trafic ?"],
            ["Version", "Quel commit et quel manifest sont actifs ?"],
            ["Cron/workers", "Les tâches requises ont-elles un heartbeat récent ?"],
            ["Dépendances", "Base, stockage, cache et providers critiques répondent-ils ?"],
          ] },
        ],
      },
      {
        title: "Logs exploitables",
        blocks: [
          { type: "list", items: [
            "Corrélation, module, opération, route normalisée et statut.",
            "Durée, nombre de requêtes SQL et version de build pour la performance.",
            "Code fournisseur normalisé, état de retry et compensation.",
            "Identifiants pseudonymisés lorsque l’enquête nécessite de relier des événements.",
            "Aucun secret, token, prompt complet, document, query string sensible ou payload de webhook brut.",
          ] },
          { type: "callout", kind: "info", title: "Métriques sans nouvelle base", text: "Les Web Vitals échantillonnés et les durées serveur sont écrits dans des logs structurés. LCP, INP, CLS, TTFB et Long Tasks peuvent être agrégés par route normalisée et build." },
        ],
      },
      {
        title: "Réponse à incident",
        blocks: [
          { type: "steps", items: [
            { title: "Qualifier", text: "Définir impact, utilisateurs, workspaces, données et période sans spéculer." },
            { title: "Contenir", text: "Désactiver la feature, retirer le trafic ou révoquer le secret selon le risque." },
            { title: "Préserver", text: "Conserver logs, version et éléments de preuve dans un espace à accès limité." },
            { title: "Corriger", text: "Préparer une modification minimale, testée et réversible." },
            { title: "Rétablir", text: "Déployer, réchauffer les caches, tester puis surveiller les signaux affectés." },
            { title: "Apprendre", text: "Documenter cause, détection tardive, garde manquante et actions datées." },
          ] },
        ],
      },
      {
        title: "Décider rollback ou hotfix",
        blocks: [
          { type: "table", headers: ["Option", "À choisir quand"], rows: [
            ["Rollback", "La version précédente est compatible avec le schéma et rétablit rapidement le service"],
            ["Feature flag", "La régression est contenue dans une capacité désactivable sans perdre les données"],
            ["Hotfix", "Le rollback serait plus risqué ou la correction est petite et prouvée"],
            ["Maintenance", "L’intégrité ou la confidentialité exigent d’arrêter temporairement les écritures"],
          ] },
          { type: "callout", kind: "warning", title: "Code et données sont deux rollbacks différents", text: "Revenir à une release ne défait pas automatiquement une migration destructive ou des appels externes déjà accomplis. Évaluer la compatibilité du schéma avant toute bascule." },
        ],
      },
    ],
  },
  {
    slug: "environnement-local-complet",
    group: "developper",
    number: "00",
    title: "Environnement local complet",
    lead: "Installer Avatawork depuis un clone, initialiser les secrets et la base, lancer PHP et Vite puis diagnostiquer les problèmes de poste.",
    readingTime: "22 min",
    keywords: ["local development", "php", "composer", "node", "npm", "sqlite", "mysql", "env", "hmr", "windows"],
    sections: [
      {
        title: "Matrice de prérequis",
        blocks: [
          { type: "table", headers: ["Composant", "Référence Avatawork 4.1.1"], rows: [
            ["PHP", "8.2 minimum ; OPcache recommandé en production"],
            ["Composer", "Version 2 compatible ; 2.10.2 utilisée par la CI de référence"],
            ["Node.js", "Version compatible avec le lockfile/Vite ; Node 24.18 en CI"],
            ["npm", "Utiliser npm ci pour reproduire exactement le lockfile"],
            ["Base", "PDO MySQL ou SQLite ; MySQL 8+ recommandé en production"],
            ["HTTP", "Apache ou Nginx/PHP-FPM ; vhost local ou routeur front controller"],
          ] },
          { type: "list", items: [
            "Extensions PHP : bcmath, ctype, curl, dom, fileinfo, gd, intl, json, libxml, mbstring, openssl, pcre, phar, simplexml, sodium, tokenizer, xml, xmlwriter et zip.",
            "Ajouter pdo_mysql pour MySQL ou pdo_sqlite pour SQLite.",
            "Xdebug ou PCOV sont utiles pour le diagnostic/couverture mais ne sont pas requis au runtime.",
            "Redis, RabbitMQ et MongoDB ne sont pas des prérequis du chemin standard.",
          ] },
          { type: "callout", kind: "danger", title: "Sodium doit être réellement chargé", text: "La simulation de plateforme Composer ne remplace pas l’extension native. Avatawork en a besoin pour chiffrer les secrets et refuse un environnement de production incomplet." },
        ],
      },
      {
        title: "Cloner et installer",
        blocks: [
          { type: "code", label: "Dépendances", code: "git clone <url-du-depot> avatawork\ncd avatawork\ngit config core.hooksPath .githooks\ncomposer install\nnpm ci" },
          { type: "paragraph", text: "Composer résout aussi les packages Avatawork déclarés sous packages/ et les installe dans extra/extensions/. N’autorisez pas globalement un plugin Composer en réponse à une erreur : les plugins attendus sont explicitement déclarés dans composer.json." },
          { type: "code", label: "Vérifier le poste", code: "composer check-platform-reqs\nphp -m\nphp -r \"echo PHP_VERSION, PHP_EOL;\"\nnode --version\nnpm --version" },
        ],
      },
      {
        title: "Créer .env",
        blocks: [
          { type: "code", label: "Linux ou macOS", code: "cp .env.example .env" },
          { type: "code", label: "PowerShell", code: "Copy-Item -LiteralPath .env.example -Destination .env" },
          { type: "paragraph", text: ".env.example est le catalogue de référence ; .env est local et ne doit jamais être commité. N’y copiez aucune clé de production." },
          { type: "code", label: "Base locale SQLite", code: "ENVIRONMENT=install\nDEBUG=false\nCACHE=false\nDB_DRIVER=sqlite\nSQLITE_PATH=C:/chemin/absolu/avatawork/var/avatawork.sqlite\nJWT_TOKEN=<secret-local-aleatoire-de-32-caracteres-ou-plus>" },
          { type: "code", label: "Base locale MySQL", code: "DB_DRIVER=mysql\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=avatawork\nDB_USER=avatawork\nDB_PASSWORD=<secret-local>\nDB_CHARSET=utf8mb4" },
        ],
      },
      {
        title: "Générer les secrets de bootstrap",
        blocks: [
          { type: "paragraph", text: "Générez trois valeurs indépendantes : JWT, clé HMAC d’audit et KEK BYOK. Les exemples ci-dessous affichent un secret dans le terminal ; utilisez-les seulement dans un environnement local contrôlé et transférez les secrets de production directement vers le secret manager." },
          { type: "code", label: "Génération locale", code: "php -r \"echo bin2hex(random_bytes(32)), PHP_EOL;\"\nphp -r \"echo base64_encode(random_bytes(32)), PHP_EOL;\"\nphp -r \"echo base64_encode(random_bytes(32)), PHP_EOL;\"" },
          { type: "code", label: "Structure factice", code: "JWT_TOKEN=<au-moins-32-caracteres>\nAUDIT_LOG_HMAC_KEYS='{\"1\":\"<base64-32-octets-ou-plus>\"}'\nAUDIT_LOG_HMAC_CURRENT_VERSION=1\nBYOK_KEK_KEYRING='{\"1\":\"<base64-strict-32-octets>\"}'\nBYOK_KEK_CURRENT_VERSION=1" },
        ],
      },
      {
        title: "Initialiser l’application",
        blocks: [
          { type: "cards", items: [
            { title: "Installateur web", text: "Avec ENVIRONMENT=install, ouvrir /install pour contrôler la plateforme, la base et créer le premier administrateur.", accent: "info" },
            { title: "CLI", text: "Configurer la base puis exécuter les migrations ; le premier administrateur reste plus sûr via le cas d’usage de l’installateur.", accent: "success" },
          ] },
          { type: "code", label: "Migration CLI", code: "php bin/console migrations:status\nphp bin/console migrations:migrate --no-interaction\nphp bin/console app:import:presets" },
          { type: "callout", kind: "warning", title: "Ne pas insérer un admin à la main", text: "Un INSERT contourne validation, hash, événements et invariants métier. Si vous automatisez le provisioning, appelez le cas d’usage existant." },
        ],
      },
      {
        title: "Lancer PHP et Vite",
        blocks: [
          { type: "code", label: "Assets avec HMR", code: "ENVIRONMENT=dev\nDEBUG=true\nCACHE=false\nHMR=1\nASSETS_SERVER=http://localhost:5173\n\n# Terminal 1\nnpm run dev" },
          { type: "paragraph", text: "Dans un second terminal, lancez un vhost local ou un serveur PHP qui route les chemins inexistants vers public/index.php. Un php -S brut avec seulement -t public ne reproduit pas toujours les règles de rewrite ; contrôlez une route profonde et pas uniquement /." },
          { type: "code", label: "Tester le rendu compilé", code: "npm run build\n# Puis HMR=0 et retrait de ASSETS_SERVER\nphp bin/console app:cache:warm --clear" },
          { type: "callout", kind: "danger", title: "DEBUG uniquement en local isolé", text: "Le mode debug peut révéler chemins, requêtes et configuration. Les gardes de production le refusent volontairement." },
        ],
      },
      {
        title: "Répertoires et permissions",
        blocks: [
          { type: "list", items: [
            "var/cache/ et var/log/ doivent être inscriptibles par le runtime.",
            "var/private/ et les emplacements d’uploads doivent rester hors document root.",
            "public/ doit être inscriptible pendant le build/déploiement, pas nécessairement par PHP en production.",
            "Sous Linux, utiliser propriétaire/groupe ciblés ; ne pas ouvrir récursivement en 0777.",
            "Sous Windows, vérifier que l’antivirus ou la synchronisation cloud ne verrouille pas SQLite, cache ou bundles.",
          ] },
        ],
      },
      {
        title: "Diagnostic du poste local",
        blocks: [
          { type: "table", headers: ["Symptôme", "Contrôle"], rows: [
            ["Page sans styles", "HMR/ASSETS_SERVER ou public/.vite/manifest.json"],
            ["Route profonde 404", "Front controller et règle de rewrite locale"],
            ["Doctrine ne se connecte pas", "Driver PDO, chemin SQLite absolu ou credentials MySQL"],
            ["Production guard en local", "ENVIRONMENT, DEBUG/CACHE et trousseaux fournis"],
            ["Plugin absent", "composer install, type avatawork-plugin, entry-class et extra/extensions"],
            ["Changements Twig invisibles", "Cache local et namespace de template correct"],
          ] },
          { type: "code", label: "Diagnostic rapide", code: "php bin/console list\nphp bin/console orm:info\nphp bin/console migrations:status\nnpm run build\ngit diff --check" },
        ],
      },
    ],
  },
  {
    slug: "backend-modules-routes-services",
    group: "developper",
    number: "00",
    title: "Backend modulaire, routes et services",
    lead: "Placer une capacité dans le bon module, respecter les dépendances DDD et raccorder routes, services et événements sans logique métier dans Twig.",
    readingTime: "20 min",
    keywords: ["ddd", "backend", "modules", "domain", "application", "infrastructure", "presentation", "psr-15", "dependency injection"],
    sections: [
      {
        title: "Topologie utile du dépôt",
        blocks: [
          { type: "table", headers: ["Chemin", "Responsabilité"], rows: [
            ["bootstrap/", "Chargement de l’environnement, conteneur et démarrage"],
            ["config/", "Providers, bootstrappers, Doctrine et registre IA"],
            ["src/", "Modules métier et couche Presentation"],
            ["resources/views/", "Layouts, pages, sections et snippets Twig"],
            ["resources/assets/", "Sources JavaScript et CSS Vite"],
            ["migrations/mysql et sqlite", "Évolution explicite des deux schémas"],
            ["packages/", "Sources des packages maintenus avec Avatawork"],
            ["extra/extensions/", "Copies installées consommées au runtime"],
          ] },
        ],
      },
      {
        title: "Règle des quatre couches",
        blocks: [
          { type: "table", headers: ["Couche", "Contient", "Ne doit pas porter"], rows: [
            ["Domain", "Entités, valeurs, événements, contrats de repository", "HTTP, Twig, client fournisseur"],
            ["Application", "Commandes, cas d’usage, orchestration", "Détails de rendu ou requêtes SQL ad hoc"],
            ["Infrastructure", "Doctrine, fichiers, mail, providers, adaptateurs", "Décisions d’interface"],
            ["Presentation", "Routes, validation, auth, Resources JSON/Twig", "Règle métier durable"],
          ] },
          { type: "callout", kind: "info", title: "Question de placement", text: "Si la règle doit rester vraie depuis HTTP, CLI, cron et un futur worker, elle appartient au domaine ou à l’application, pas au handler de page." },
        ],
      },
      {
        title: "Cycle HTTP et persistance",
        blocks: [
          { type: "code", label: "Cycle d’une requête", code: "Navigateur / client API\n  → public/index.php\n  → requête PSR-7\n  → middleware et route PSR-15\n  → RequestHandler Presentation\n  → service Application / Domain\n  → repository Infrastructure\n  → ResponsePersistenceFinalizer\n  → réponse" },
          { type: "paragraph", text: "Le finaliseur coordonne le flush HTTP. Un service ne doit pas multiplier les flush sans raison transactionnelle ; en CLI et cron, le flush est explicite. Une action externe irréversible doit être ordonnée avec la persistance, l’idempotence et une éventuelle compensation." },
        ],
      },
      {
        title: "Ajouter une route",
        blocks: [
          { type: "steps", items: [
            { title: "Définir le contrat", text: "Méthode, chemin, entrée, sortie, codes d’erreur et rôle attendu." },
            { title: "Créer le handler", text: "Valider les données, résoudre l’identité et déléguer au cas d’usage." },
            { title: "Appliquer l’accès", text: "Vérifier workspace, ressource et action avec le contrôle du module." },
            { title: "Construire la Resource", text: "Exposer uniquement les champs contractuels et retirer secrets/PII inutiles." },
            { title: "Synchroniser OpenAPI", text: "Mettre à jour le contrat utilisateur ou admin puis exécuter le contrôle de routes." },
            { title: "Tester les refus", text: "Autre workspace, rôle insuffisant, ressource absente, entrée invalide et retry." },
          ] },
          { type: "code", label: "Contrôle OpenAPI", code: "php bin/sync-openapi-routes.php --check" },
        ],
      },
      {
        title: "Conteneur et bootstrappers",
        blocks: [
          { type: "paragraph", text: "Le conteneur est construit pendant bootstrap/container.php. Les providers techniques précèdent les bootstrappers métier ; leur ordre dans config/bootstrappers.php est une dépendance opérationnelle, pas un classement esthétique." },
          { type: "list", items: [
            "Préférer l’injection de contrats plutôt que la résolution globale d’un service.",
            "Enregistrer une implémentation Infrastructure pour une interface Domain/Application.",
            "Éviter d’instancier au bootstrap les clients IA et registres coûteux ; les résoudre au premier usage.",
            "Documenter toute dépendance d’ordre entre modules et la couvrir par un test de bootstrap.",
          ] },
        ],
      },
      {
        title: "Événements et effets externes",
        blocks: [
          { type: "list", items: [
            "Un événement de domaine décrit un fait acquis, pas une intention ambiguë.",
            "Un listener externe doit tolérer le rejeu et conserver une clé d’idempotence.",
            "Ne pas envoyer d’e-mail ou créditer un compte avant que la transaction requise soit durable.",
            "Journaliser le résultat normalisé et l’état de compensation sans payload sensible.",
            "Les plugins enregistrent leurs listeners via le mapper, sans modifier le cœur du module émetteur.",
          ] },
        ],
      },
    ],
  },
  {
    slug: "frontend-vite-hmr",
    group: "developper",
    number: "00",
    title: "Front-end, Vite et HMR",
    lead: "Comprendre le rendu Twig, les îlots Alpine, les surfaces React/Tiptap et le cycle d’assets de développement à production.",
    readingTime: "19 min",
    keywords: ["twig", "alpine", "react", "tiptap", "vite", "hmr", "css", "assets", "islands"],
    sections: [
      {
        title: "Choisir la bonne technologie",
        blocks: [
          { type: "cards", items: [
            { title: "Twig", text: "HTML initial, layouts, pages, sections et contrôle de rendu serveur." },
            { title: "Alpine.js", text: "État local, formulaires, menus et îlots de page sans application React complète.", accent: "info" },
            { title: "React", text: "Surfaces graphiques complexes et fortement interactives comme Visual Studio.", accent: "success" },
            { title: "Tiptap", text: "Documents structurés, outils de blocs, sélection et collaboration éditoriale.", accent: "warning" },
          ] },
          { type: "callout", kind: "neutral", title: "Pas une SPA unique", text: "Avatawork conserve le SSR et améliore chaque surface selon son besoin. N’introduisez pas React pour un simple formulaire ou un menu déjà bien servi par Twig et Alpine." },
        ],
      },
      {
        title: "Sources et artefacts",
        blocks: [
          { type: "table", headers: ["Chemin", "Statut"], rows: [
            ["resources/assets/", "Source JavaScript, CSS, composants et entrées Vite"],
            ["resources/views/", "Source Twig"],
            ["public/.vite/manifest.json", "Manifest généré résolu en production"],
            ["public/assets ou chunks", "Artefacts générés, jamais source à modifier"],
            ["packages/.../assets", "Assets packagés d’un thème ou plugin"],
          ] },
        ],
      },
      {
        title: "HMR local",
        blocks: [
          { type: "code", label: "Configuration", code: "ENVIRONMENT=dev\nDEBUG=true\nCACHE=false\nHMR=1\nASSETS_SERVER=http://localhost:5173\n\nnpm run dev" },
          { type: "paragraph", text: "Le navigateur reçoit les entrées depuis Vite. Si la page charge toujours les bundles compilés, contrôlez HMR, l’URL ASSETS_SERVER, le port et la connectivité WebSocket. THEME_ASSETS_SERVER et CHATBOT_ASSETS_SERVER concernent des bundles développés séparément." },
        ],
      },
      {
        title: "Îlots Alpine",
        blocks: [
          { type: "list", items: [
            "Démarrer immédiatement le shell, les stores et composants légers.",
            "Charger module et catalogue de langue d’un îlot en parallèle.",
            "Initialiser Alpine sur la racine de l’îlot, pas à nouveau sur tout le document.",
            "Annuler une requête lorsqu’un changement de ressource la rend obsolète.",
            "Mettre à jour l’état local après mutation puis invalider seulement la collection concernée.",
          ] },
          { type: "callout", kind: "warning", title: "x-data sur body", text: "Un état de page lourd porté par body retarde et couple l’ensemble de l’application. Placez-le sur la racine fonctionnelle qui le consomme." },
        ],
      },
      {
        title: "Chargement des composants lourds",
        blocks: [
          { type: "list", items: [
            "Importer le CSS spécialisé depuis le module qui en a besoin.",
            "Charger datepicker, dropzone, téléphone, graphiques, audio et Markdown à la première présence ou utilisation.",
            "Utiliser React.lazy/Suspense localement pour que le canvas principal reste utilisable.",
            "Créer AudioContext seulement après une interaction utilisateur.",
            "Déclencher ApexCharts lorsque son conteneur devient visible.",
          ] },
        ],
      },
      {
        title: "Build de production",
        blocks: [
          { type: "code", label: "Compilation", code: "npm ci\nnpm run assets:locales\nnpm run assets:icons\nnpm run build\nnpm run qa:performance" },
          { type: "paragraph", text: "Le déploiement doit publier le manifest et tous les chunks du même build. Une page HTML de la nouvelle release avec les assets de l’ancienne produit des 404 ou une interface partiellement initialisée." },
        ],
      },
      {
        title: "Conventions de fluidité et accessibilité",
        blocks: [
          { type: "list", items: [
            "Animer surtout opacity et transform ; éviter transition-all.",
            "Conserver hover/pressed entre 100 et 150 ms, menus/modales entre 160 et 200 ms.",
            "Prévoir prefers-reduced-motion et le focus clavier visible.",
            "Réserver l’espace des médias et loaders pour éviter les sauts de layout.",
            "Laisser les utilitaires hidden/dark/group-data prioritaires sur la base des icônes.",
          ] },
        ],
      },
    ],
  },
  {
    slug: "doctrine-migrations-persistance",
    group: "developper",
    number: "00",
    title: "Doctrine, migrations et persistance",
    lead: "Faire évoluer les entités et les deux schémas supportés, maîtriser l’Unit of Work et tester les upgrades sans schema:update en production.",
    readingTime: "19 min",
    keywords: ["doctrine", "orm", "dbal", "migrations", "mysql", "sqlite", "unit of work", "repositories"],
    sections: [
      {
        title: "Modèle de persistance",
        blocks: [
          { type: "paragraph", text: "Doctrine ORM 3 et DBAL 4 implémentent les repositories des modules. Les entités sont mappées par attributs PHP. MySQL est la cible de production ; SQLite couvre développement léger, tests et installation fraîche." },
          { type: "callout", kind: "info", title: "UUID binaire", text: "Plusieurs identifiants sont stockés via un type Doctrine personnalisé. Ne comparez pas directement leur forme texte à une colonne binaire dans du SQL ad hoc." },
        ],
      },
      {
        title: "Unit of Work et flush",
        blocks: [
          { type: "list", items: [
            "persist/enregistrer prépare l’Unit of Work ; cela ne prouve pas que l’écriture est déjà durable.",
            "Le chemin HTTP finalise via ResponsePersistenceFinalizer.",
            "Les commandes console et cron effectuent leur flush explicitement.",
            "Éviter les flush intermédiaires qui brisent l’atomicité sans bénéfice démontré.",
            "Coordonner réservation de crédits, appel fournisseur et compensation autour de la persistance réelle.",
          ] },
        ],
      },
      {
        title: "Créer une évolution de schéma",
        blocks: [
          { type: "steps", items: [
            { title: "Modifier le modèle", text: "Faire évoluer entité, value object et mapping dans le module propriétaire." },
            { title: "Écrire MySQL", text: "Créer une migration explicite, indexée et réversible lorsque raisonnable." },
            { title: "Écrire SQLite", text: "Produire l’équivalent en tenant compte des limitations du driver." },
            { title: "Tester frais", text: "Installer une base vide et exécuter tout le bootstrap." },
            { title: "Tester upgrade", text: "Migrer un snapshot représentatif avec données existantes." },
            { title: "Préparer rollback", text: "Décrire la compatibilité avec l’ancienne release et les étapes irréversibles." },
          ] },
          { type: "callout", kind: "danger", title: "Pas de schema:update --force en production", text: "Les migrations versionnées sont le contrat de déploiement. Une mise à jour automatique du schéma contourne revue, ordre et rollback." },
        ],
      },
      {
        title: "Commandes utiles",
        blocks: [
          { type: "code", label: "Doctrine", code: "php bin/console migrations:status\nphp bin/console migrations:list\nphp bin/console migrations:migrate --no-interaction\nphp bin/console migrations:up-to-date\nphp bin/console orm:validate-schema\nphp bin/console orm:info" },
        ],
      },
      {
        title: "Index, contraintes et concurrence",
        blocks: [
          { type: "list", items: [
            "Indexer les clés de tenant et les colonnes réellement utilisées dans les filtres/joins.",
            "Protéger en base les unicités métier qui doivent résister aux requêtes simultanées.",
            "Conserver devise et montants en unités adaptées, sans flottant binaire pour la finance.",
            "Paginer les listes volumineuses par curseur stable.",
            "Éviter les N+1 : grouper compteurs, relations et liens dans des requêtes dédiées.",
          ] },
        ],
      },
      {
        title: "Données, options et secrets",
        blocks: [
          { type: "paragraph", text: "Les options persistées passent par OptionResolver. Les champs sensibles passent par OptionStorageCodec/OptionSecretCipher et sont masqués dans l’administration. Les secrets requis avant l’accès à la base — JWT, HMAC, KEK — restent dans l’environnement ou un secret manager." },
          { type: "list", items: [
            "Ne pas lire directement la ligne d’option pour afficher un secret.",
            "Ne pas contourner le codec lors d’un import ou d’une migration.",
            "Ne pas sérialiser toutes les options dans un endpoint de diagnostic.",
            "Fermer les flags LEGACY_READ immédiatement après migration du plaintext et vérification.",
          ] },
        ],
      },
    ],
  },
  {
    slug: "developper-plugin",
    group: "developper",
    number: "00",
    title: "Développer un plugin",
    lead: "Créer un package Composer Avatawork, déclarer son point d’entrée et enregistrer routes, services, vues et événements sans modifier le cœur.",
    readingTime: "21 min",
    keywords: ["plugin", "composer package", "entry-class", "boot", "routes", "events", "extra extensions"],
    sections: [
      {
        title: "Source, artefact et runtime",
        blocks: [
          { type: "table", headers: ["Emplacement", "Usage"], rows: [
            ["packages/vendor/name", "Source maintenue dans le dépôt Avatawork"],
            ["extra/artifacts", "Archives/packages locaux mis à disposition de Composer"],
            ["extra/extensions/vendor/name", "Copie installée et chargée au runtime"],
          ] },
          { type: "callout", kind: "danger", title: "Ne pas corriger extra/extensions", text: "Cette copie peut être remplacée au prochain composer install/update. Modifiez le package source, testez puis réinstallez-le." },
        ],
      },
      {
        title: "composer.json minimal",
        blocks: [
          { type: "code", label: "Package plugin", code: "{\n  \"name\": \"acme/avatawork-example\",\n  \"type\": \"avatawork-plugin\",\n  \"require\": {\n    \"avatawork/composer\": \"^1.0\"\n  },\n  \"autoload\": {\n    \"psr-4\": {\n      \"Acme\\\\Example\\\\\": \"src/\"\n    }\n  },\n  \"extra\": {\n    \"entry-class\": \"Acme\\\\Example\\\\Plugin\",\n    \"title\": \"Example\",\n    \"description\": \"Extension Avatawork de démonstration\",\n    \"status\": \"active\"\n  }\n}" },
          { type: "paragraph", text: "Le type déclenche l’installateur Composer Avatawork. entry-class désigne la classe de bootstrap. La compatibilité de versions et les dépendances doivent être explicites ; ne supposez pas qu’un service interne restera stable sans contrat." },
        ],
      },
      {
        title: "Point d’entrée",
        blocks: [
          { type: "code", label: "Plugin.php", code: "<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Example;\n\nuse Plugin\\Domain\\Context;\nuse Plugin\\Domain\\PluginInterface;\n\nfinal class Plugin implements PluginInterface\n{\n    public function boot(Context $context): void\n    {\n        // Enregistrer les intégrations du plugin.\n    }\n}" },
          { type: "paragraph", text: "Les dépendances peuvent être injectées dans le constructeur. Les plugins de référence ajoutent par exemple un chemin Twig, un répertoire d’attributs de route, une passerelle de paiement ou des listeners d’événements." },
        ],
      },
      {
        title: "Enregistrer routes, vues et événements",
        blocks: [
          { type: "list", items: [
            "Ajouter les classes routées à AttributeMapper au lieu de modifier la table centrale.",
            "Ajouter un namespace de templates au FilesystemLoader pour éviter les collisions.",
            "Enregistrer les listeners via le mapper d’événements et les rendre idempotents.",
            "Enregistrer une passerelle ou un provider via sa factory publique.",
            "Conserver validation, contrôle d’accès, CSRF/signature et isolation workspace des surfaces du cœur.",
          ] },
        ],
      },
      {
        title: "Assets, options et données",
        blocks: [
          { type: "list", items: [
            "Déclarer les assets publics du package dans extra.public lorsqu’ils doivent être installés.",
            "Versionner les fichiers générés nécessaires au package distribué, mais garder leur source dans le package de développement.",
            "Stocker les credentials via les services d’options protégées, jamais en clair dans composer.json.",
            "Fournir des migrations pour chaque driver supporté si le plugin persiste des données.",
            "Prévoir désinstallation, conservation ou export des données avant suppression du plugin.",
          ] },
        ],
      },
      {
        title: "Installer et diagnostiquer",
        blocks: [
          { type: "code", label: "Cycle local", code: "composer dump-autoload\ncomposer install\nphp bin/console app:cache:warm --clear\n# Puis activer/initialiser l’extension dans l’administration" },
          { type: "table", headers: ["Symptôme", "Cause probable"], rows: [
            ["Plugin non découvert", "Type Composer, chemin installé ou cache de découverte"],
            ["Classe introuvable", "PSR-4 ou dump-autoload"],
            ["Interface refusée", "entry-class n’implémente pas PluginInterface"],
            ["Route 404", "Mapper non alimenté ou cache de routes ancien"],
            ["Vue inconnue", "Namespace Twig non enregistré"],
          ] },
        ],
      },
      {
        title: "Checklist de livraison",
        blocks: [
          { type: "list", items: [
            "Compatibilité Avatawork et dépendances documentées.",
            "Tests fonctionnels, refus inter-workspace et entrées invalides.",
            "Uploads, URLs, webhooks et secrets passés par les gardes du socle.",
            "Aucun import global lourd ni asset injecté sur toutes les pages sans nécessité.",
            "Migration, désinstallation et rollback testés.",
            "README d’installation, configuration et support fourni.",
          ] },
        ],
      },
    ],
  },
  {
    slug: "developper-theme-twig",
    group: "developper",
    number: "00",
    title: "Développer un thème et utiliser Twig",
    lead: "Personnaliser l’expérience publique, structurer layouts et sections et consommer les objets Twig Avatawork sans reproduire la logique métier.",
    readingTime: "20 min",
    keywords: ["theme", "twig", "layouts", "sections", "snippets", "theme objects", "vite", "public site"],
    sections: [
      {
        title: "Trois niveaux de personnalisation",
        blocks: [
          { type: "cards", items: [
            { title: "Administration", text: "Logo, couleurs, textes, politiques et options prévues, sans code." },
            { title: "Adapter le thème", text: "Modifier la source du package de thème et reconstruire ses assets.", accent: "info" },
            { title: "Créer un thème", text: "Nouveau package avatawork-theme avec templates, assets et traductions propres.", accent: "success" },
          ] },
          { type: "callout", kind: "warning", title: "Choisir le niveau le plus petit", text: "Une couleur ou un logo ne justifie pas un fork complet du thème. Plus le package diverge, plus chaque mise à jour exige une revue des contrats Twig et des états d’interface." },
        ],
      },
      {
        title: "Structure du thème public livré",
        blocks: [
          { type: "table", headers: ["Chemin", "Contenu"], rows: [
            ["layouts/theme.twig", "Enveloppe générale du site public"],
            ["templates/", "Pages telles que accueil, cas d’usage et demande de démo"],
            ["sections/", "Hero, produit, collaboration, workflow, CTA, footer"],
            ["snippets/", "Fragments réutilisables plus petits"],
            ["assets/ et .vite/", "Bundles distribués et manifest"],
            ["locale/<langue>/LC_MESSAGES/theme.po", "Traductions du thème"],
          ] },
        ],
      },
      {
        title: "composer.json du thème",
        blocks: [
          { type: "code", label: "Structure conceptuelle", code: "{\n  \"name\": \"acme/avatawork-theme\",\n  \"type\": \"avatawork-theme\",\n  \"require\": { \"avatawork/composer\": \"^1.0\" },\n  \"extra\": {\n    \"title\": \"Thème Acme\",\n    \"description\": \"Expérience publique Avatawork\",\n    \"public\": [\n      { \"source\": \"assets/theme.css\", \"target\": \"assets/theme.css\" },\n      { \"source\": \"assets/theme.js\", \"target\": \"assets/theme.js\" },\n      \".vite\"\n    ],\n    \"status\": \"active\"\n  }\n}" },
        ],
      },
      {
        title: "Contrats Twig disponibles",
        blocks: [
          { type: "table", headers: ["Objet", "Usage sûr"], rows: [
            ["option", "Réglages publics résolus ; tester is defined/default avant une valeur optionnelle"],
            ["user", "Utilisateur courant uniquement sur les pages où une session existe"],
            ["environment / env", "Flags et contexte technique explicitement exposés à Twig"],
            ["theme", "Métadonnées et résolution d’assets du thème actif"],
            ["route/page data", "DTO fourni par le handler pour cette page précise"],
          ] },
          { type: "callout", kind: "danger", title: "Twig n’est pas un repository", text: "N’effectuez pas de requêtes métier depuis le template. Le handler prépare un DTO borné et le thème ne doit pas élargir les données exposées." },
        ],
      },
      {
        title: "Assets et développement séparé",
        blocks: [
          { type: "code", label: "Serveur d’assets du thème", code: "THEME_ASSETS_SERVER=http://localhost:5174" },
          { type: "list", items: [
            "Compiler JavaScript/CSS du thème avec son propre manifest.",
            "Tester sans serveur d’assets pour reproduire exactement la distribution.",
            "Importer le CSS spécialisé seulement dans les pages concernées.",
            "Conserver les classes d’icônes ti ti-* ou déclarer les usages dynamiques du thème.",
            "Vérifier clair, sombre, mobile, clavier, reduced motion et impression si prévue.",
          ] },
        ],
      },
      {
        title: "États indispensables",
        blocks: [
          { type: "list", items: [
            "Chargement avec dimensions stables, sans masquer toute la page.",
            "Liste vide compréhensible et action suivante explicite.",
            "Erreur locale avec retry lorsque l’action peut être rejouée.",
            "Contenu absent ou option non configurée sans exception Twig.",
            "Navigation, focus et contraste préservés même avec la marque personnalisée.",
          ] },
        ],
      },
    ],
  },
  {
    slug: "traductions-catalogues",
    group: "developper",
    number: "00",
    title: "Traductions et catalogues",
    lead: "Extraire les chaînes PHP, Twig et JavaScript, maintenir les fichiers PO et générer les catalogues hashés chargés par les îlots.",
    readingTime: "16 min",
    keywords: ["localization", "translations", "gettext", "po", "msgid", "msgstr", "catalog", "locale"],
    sections: [
      {
        title: "Deux familles de catalogues",
        blocks: [
          { type: "table", headers: ["Zone", "Emplacement"], rows: [
            ["Application", "locale/<langue>/LC_MESSAGES et catalogues générés des assets"],
            ["Thème", "packages/<theme>/locale/<langue>/LC_MESSAGES/theme.po"],
            ["E-mails", "Modèles localisés sous resources/emails/<langue> avec fallback racine"],
          ] },
          { type: "paragraph", text: "Une langue activée doit couvrir l’application, les surfaces du thème et les e-mails critiques. Un menu traduit avec une récupération de compte non traduite n’est pas un parcours complet." },
        ],
      },
      {
        title: "Écrire un message traduisible",
        blocks: [
          { type: "list", items: [
            "Utiliser une phrase complète comme msgid plutôt que concaténer plusieurs fragments.",
            "Conserver les variables nommées et documenter leur sens.",
            "Ne pas inclure HTML arbitraire dans une traduction destinée à du texte brut.",
            "Prévoir pluriels, dates, nombres et devise selon la locale.",
            "Éviter d’utiliser un libellé visible comme identifiant métier persistant.",
          ] },
        ],
      },
      {
        title: "Extraction et génération",
        blocks: [
          { type: "steps", items: [
            { title: "Extraire", text: "Recenser les chaînes PHP, Twig et les appels JavaScript littéraux." },
            { title: "Fusionner", text: "Mettre à jour les fichiers PO sans écraser les traductions existantes." },
            { title: "Traduire", text: "Renseigner msgstr, pluriels et métadonnées UTF-8." },
            { title: "Déclarer le dynamique", text: "Ajouter les clés impossibles à scanner dans l’allowlist versionnée." },
            { title: "Construire", text: "Générer les JSON par langue et laisser Vite produire les noms hashés." },
            { title: "Tester", text: "Changer de langue, vider le cache et parcourir UI, e-mails et erreurs." },
          ] },
          { type: "code", label: "Commandes", code: "php bin/console app:locale:extract\nnpm run assets:locales\nnpm run build" },
        ],
      },
      {
        title: "Catalogues JavaScript",
        blocks: [
          { type: "paragraph", text: "Les traductions JavaScript ne sont pas injectées intégralement dans le HTML. Le catalogue de la langue active est un asset Vite hashé, chargé une fois et conservé dans le cache navigateur. Un îlot peut charger en parallèle son module et le catalogue requis." },
          { type: "callout", kind: "warning", title: "Clé dynamique invisible au scanner", text: "Un appel construit comme __(prefix + status) ne peut pas toujours être découvert. Déclarez toutes les valeurs attendues dans l’allowlist et ajoutez un test qui échoue si une référence statique n’est pas couverte." },
        ],
      },
      {
        title: "Contrôle qualité linguistique",
        blocks: [
          { type: "list", items: [
            "Vérifier les chaînes longues sur mobile et dans les boutons.",
            "Tester une locale RTL si l’instance l’active.",
            "Contrôler formats de date, séparateurs décimaux et affichage monétaire.",
            "Rechercher les msgstr vides, fuzzy et placeholders divergents.",
            "Tester fallback quand un thème ou e-mail ne possède pas encore la traduction.",
          ] },
        ],
      },
    ],
  },
  {
    slug: "tests-qualite-ci",
    group: "developper",
    number: "00",
    title: "Tests, qualité et intégration continue",
    lead: "Choisir le bon niveau de test, exécuter les portes PHP/JavaScript et livrer une Pull Request traçable avec sécurité et performance contrôlées.",
    readingTime: "21 min",
    keywords: ["tests", "phpunit", "vitest", "playwright", "ci", "qa", "security", "performance", "pull request"],
    sections: [
      {
        title: "Pyramide de validation",
        blocks: [
          { type: "table", headers: ["Niveau", "Couvre"], rows: [
            ["PHPUnit", "Domaine, application, repositories, handlers et contrôles d’accès"],
            ["Vitest", "Modules front, stores, annulation/déduplication et générateurs d’assets"],
            ["Playwright", "Parcours authentifiés, navigation, streaming, upload et accessibilité"],
            ["Build/QA", "Bundles, budgets, registre modèles, supply chain et contrats générés"],
            ["Smoke release", "Commit servi, santé, compte réel de test et intégrations critiques"],
          ] },
        ],
      },
      {
        title: "Portes PHP",
        blocks: [
          { type: "code", label: "Qualité PHP", code: "composer unit-test\ncomposer phpstan\ncomposer phpcs\ncomposer phpmd\ncomposer analyse\ncomposer qa:uploads\ncomposer qa:sqlite" },
          { type: "paragraph", text: "Pendant l’itération, lancez d’abord le test ciblé. Avant Pull Request, exécutez la suite proportionnée au périmètre puis la porte complète demandée par la CI." },
        ],
      },
      {
        title: "Portes JavaScript et E2E",
        blocks: [
          { type: "code", label: "Qualité front", code: "npm run test:unit\nnpm run build\nnpm run qa:performance\nnpm run test:e2e\nnpm run test:e2e:chat:required\nnpm run test:smoke:promptkit" },
          { type: "list", items: [
            "Utiliser des fixtures déterministes et isolées par workspace.",
            "Intercepter les fournisseurs externes ou employer leurs environnements de test.",
            "Tester succès, erreur, délai, annulation et double clic/retry.",
            "Garder les scénarios critiques ciblés rapides ; réserver les matrices longues à la CI." ,
          ] },
        ],
      },
      {
        title: "Portes spécialisées",
        blocks: [
          { type: "code", label: "Audits spécialisés", code: "npm run qa:falai\nnpm run qa:visual-studio:models\nnpm run qa:static-debt\nnpm run qa:supply-chain\nnpm run sbom:generate\nnpm run sbom:validate\nphp bin/sync-openapi-routes.php --check" },
          { type: "paragraph", text: "Une modification de modèle, provider, route, asset universel ou dépendance doit exécuter la porte spécialisée correspondante. Le build seul ne valide ni le routage IA ni la supply chain." },
        ],
      },
      {
        title: "Tests de sécurité obligatoires",
        blocks: [
          { type: "list", items: [
            "Utilisateur d’un autre workspace et header de workspace falsifié.",
            "CSRF/origine sur chaque écriture authentifiée par cookie.",
            "Signature, replay et idempotence des webhooks.",
            "MIME réel, taille, nom, archive et chemin pour les uploads.",
            "SSRF, redirections et résolution DNS pour les URLs externes.",
            "Aucun secret/PII dans réponse, exception, fixture, snapshot ou log.",
          ] },
        ],
      },
      {
        title: "Performance et budgets",
        blocks: [
          { type: "list", items: [
            "JavaScript universel initial ≤ 120 Ko gzip.",
            "CSS universel ≤ 55 Ko gzip.",
            "Polices/icônes initiales ≤ 150 Ko.",
            "Aucun chunk individuel > 200 Ko gzip sans exception documentée.",
            "Groupe initial Visual Studio ≤ 250 Ko gzip.",
            "Pas d’import complet de highlight.js ni de CSS Editor dans le socle.",
          ] },
          { type: "callout", kind: "info", title: "Mesurer le parcours, pas seulement le bundle", text: "Comparez TTFB, LCP, INP, CLS, requêtes métier et Long Tasks avant/après. Une réduction de bundle qui ajoute trois appels bloquants n’améliore pas forcément l’expérience." },
        ],
      },
      {
        title: "Checklist Pull Request",
        blocks: [
          { type: "list", items: [
            "Le module propriétaire et l’invariant métier sont explicites.",
            "Permissions, multi-tenant, erreurs, retries et états partiels sont testés.",
            "Migrations MySQL/SQLite et rollback sont documentés si nécessaire.",
            "OpenAPI, configuration, sécurité, installation et données sont mis à jour selon le changement.",
            "Aucun artefact généré, cache, log, secret ou copie public_html accidentel n’est inclus.",
            "git diff --check et toutes les portes ciblées passent sur le commit livré.",
          ] },
        ],
      },
    ],
  },
  {
    slug: "cles-byok-workspace",
    group: "collaborer",
    number: "00",
    title: "Clés BYOK de l’espace",
    lead: "Permettre au propriétaire d’un workspace d’utiliser ses propres credentials fournisseurs sans confondre coût fournisseur, droits Avatawork et clés API utilisateur.",
    readingTime: "13 min",
    keywords: ["byok", "workspace", "provider keys", "encryption", "owner", "billing"],
    sections: [
      {
        title: "Ce que BYOK change",
        blocks: [
          { type: "paragraph", text: "BYOK associe une clé de fournisseur IA au workspace. Lorsqu’un provider et un modèle autorisent ce mode, Avatawork peut appeler le fournisseur avec cette clé au lieu du credential système. La clé n’est jamais une clé d’accès à l’API Avatawork." },
          { type: "table", headers: ["Clé", "Authentifie auprès de"], rows: [
            ["BYOK", "OpenAI, Anthropic ou autre fournisseur configuré"],
            ["X-Api-Key", "API Avatawork au nom d’un utilisateur"],
            ["JWT_TOKEN", "Sessions internes signées par l’instance"],
          ] },
        ],
      },
      {
        title: "Qui peut gérer les clés",
        blocks: [
          { type: "list", items: [
            "Le propriétaire du workspace ajoute, remplace ou retire les credentials autorisés.",
            "Les membres ne voient jamais la valeur en clair et ne peuvent pas l’extraire via l’API.",
            "L’administration décide quels fournisseurs et modèles acceptent BYOK.",
            "Le credential système sert de fallback seulement selon la politique explicite du provider.",
            "Une rotation remplace la valeur sans exposer l’ancienne dans le formulaire." ,
          ] },
        ],
      },
      {
        title: "Chiffrement par enveloppe",
        blocks: [
          { type: "paragraph", text: "Chaque secret est chiffré avec une clé de données, elle-même enveloppée par une KEK versionnée. L’enveloppe conserve la version requise pour le déchiffrement et lie le ciphertext à son contexte. La primitive repose sur libsodium." },
          { type: "callout", kind: "danger", title: "Sauvegarder les anciennes KEK", text: "Retirer une version avant ré-enveloppement complet — ou sans considérer les sauvegardes historiques — peut rendre les clés BYOK irrécupérables." },
        ],
      },
      {
        title: "Coût, plans et sessions",
        blocks: [
          { type: "paragraph", text: "Le fournisseur facture le titulaire de la clé BYOK, mais Avatawork continue d’appliquer capacités activées, contrôle d’accès, limites de plan et mode d’usage du site. En mode session, la clé personnelle ne contourne ni la fenêtre ni les droits fonctionnels." },
        ],
      },
      {
        title: "Test de réception",
        blocks: [
          { type: "list", items: [
            "Ajouter une clé valide avec le propriétaire et confirmer qu’elle reste masquée.",
            "Vérifier qu’un membre peut utiliser le modèle sans lire le secret.",
            "Tester clé invalide, quota fournisseur, révocation et remplacement.",
            "Contrôler le fallback système attendu et l’absence de fallback lorsque la politique l’interdit.",
            "Confirmer qu’aucun log, erreur ou export ne contient le credential." ,
          ] },
        ],
      },
    ],
  },
  {
    slug: "recherche-ingestion-connecteurs",
    group: "administrer",
    number: "00",
    title: "Recherche, ingestion et connecteurs",
    lead: "Configurer la recherche web, le crawl et les sources externes en conservant la protection SSRF, les limites de volume et la traçabilité des contenus ingérés.",
    readingTime: "16 min",
    keywords: ["serper", "searchapi", "firecrawl", "youtube", "ingestion", "crawl", "ssrf", "connectors"],
    sections: [
      {
        title: "Services observés",
        blocks: [
          { type: "table", headers: ["Service", "Usage"], rows: [
            ["Serper", "Recherche web"],
            ["SearchAPI", "Recherche web alternative"],
            ["Firecrawl", "Crawl, extraction et ingestion de pages"],
            ["YouTube / Google API", "Métadonnées et ingestion YouTube selon configuration"],
            ["Outils internes", "Lecture URL, sitemap, extraction et recherche dans les sources"],
          ] },
          { type: "paragraph", text: "Chaque connecteur nécessite son credential, sa limite et un test minimal. La présence d’une clé ne rend pas automatiquement le service disponible dans tous les assistants ou plans." },
        ],
      },
      {
        title: "Protection SSRF",
        blocks: [
          { type: "list", items: [
            "Accepter uniquement les schémas et ports utiles.",
            "Résoudre le DNS puis bloquer les réseaux privés, loopback, link-local et réservés.",
            "Réévaluer chaque redirection au lieu de faire confiance à l’URL initiale.",
            "Limiter taille, durée, nombre de pages et profondeur de crawl.",
            "Ne jamais transmettre automatiquement les cookies de session Avatawork à une URL externe.",
          ] },
          { type: "callout", kind: "danger", title: "Une URL publique peut rediriger en interne", text: "La validation syntaxique du premier lien ne suffit pas. DNS rebinding et redirections exigent une vérification à chaque connexion effective." },
        ],
      },
      {
        title: "Pipeline d’ingestion",
        blocks: [
          { type: "steps", items: [
            { title: "Prévisualiser", text: "Afficher les URLs et volumes candidats avant un crawl étendu." },
            { title: "Récupérer", text: "Appliquer timeouts, taille maximale, type de contenu et garde SSRF." },
            { title: "Extraire", text: "Conserver le texte utile et retirer scripts, navigation répétitive et données non autorisées." },
            { title: "Indexer", text: "Créer les unités de connaissance dans le workspace exact avec provenance." },
            { title: "Tester", text: "Interroger une information factuelle et vérifier la source citée." },
            { title: "Maintenir", text: "Définir actualisation, détection de changement et suppression de la source." },
          ] },
        ],
      },
      {
        title: "Limites et conformité",
        blocks: [
          { type: "list", items: [
            "Respecter droits d’accès, conditions du site et données personnelles.",
            "Ne pas indexer une zone authentifiée sans mandat explicite et mécanisme dédié.",
            "Conserver URL source, date d’accès et état de traitement pour la traçabilité.",
            "Supprimer embeddings et index dérivés lorsque la source est effacée.",
            "Limiter les coûts de crawl et d’embedding par workspace et par opération." ,
          ] },
        ],
      },
    ],
  },
  {
    slug: "paiements-webhooks-fulfillment",
    group: "administrer",
    number: "00",
    title: "Paiements, webhooks et attribution",
    lead: "Configurer Stripe, PayPal ou Paystack et n’accorder crédits ou abonnements qu’après une validation financière complète et idempotente.",
    readingTime: "17 min",
    keywords: ["stripe", "paypal", "paystack", "payments", "webhooks", "fulfillment", "idempotency", "offline payments"],
    sections: [
      {
        title: "Passerelles disponibles",
        blocks: [
          { type: "table", headers: ["Passerelle", "Configuration clé"], rows: [
            ["Stripe", "Clés test/live et secret de signature du webhook par environnement"],
            ["PayPal", "Client ID, secret et webhook ID sandbox/live"],
            ["Paystack", "Extension installée, clés, callbacks et devise"],
            ["Hors ligne", "Feature gate explicite et procédure humaine de validation"],
          ] },
          { type: "callout", kind: "warning", title: "Séparer test et production", text: "Une clé ou un webhook sandbox ne doit jamais activer un droit live. Vérifiez mode, domaine, devise et identifiant de passerelle avant ouverture des paiements." },
        ],
      },
      {
        title: "Validation avant attribution",
        blocks: [
          { type: "steps", items: [
            { title: "Authentifier", text: "Vérifier signature sur le corps brut et endpoint d’environnement attendu." },
            { title: "Dédupliquer", text: "Enregistrer l’identifiant d’événement et retourner le même résultat sur rejeu." },
            { title: "Relier", text: "Retrouver la commande et le workspace attendus sans faire confiance aux seuls metadata entrants." },
            { title: "Comparer", text: "Valider montant, devise, produit/snapshot et état final du paiement." },
            { title: "Attribuer", text: "Créer une seule écriture de crédits ou activer un seul abonnement." },
            { title: "Auditer", text: "Journaliser identifiants métier et résultat sans secrets ni payload financier complet." },
          ] },
          { type: "callout", kind: "danger", title: "Un statut paid ne suffit pas", text: "Sans signature, montant, devise, commande, workspace et idempotence, un événement peut créditer le mauvais compte ou être rejoué plusieurs fois." },
        ],
      },
      {
        title: "Endpoints et secrets",
        blocks: [
          { type: "table", headers: ["Passerelle", "Route de webhook"], rows: [
            ["Stripe", "/webhooks/stripe"],
            ["PayPal", "/webhooks/paypal"],
            ["Paystack", "Route fournie par l’extension installée"],
          ] },
          { type: "list", items: [
            "Conserver un secret de signature distinct par environnement.",
            "Ne pas journaliser le body brut après diagnostic contrôlé.",
            "Répondre rapidement puis déplacer les traitements longs vers un job idempotent.",
            "Surveiller signatures invalides, retards, échecs répétés et commandes orphelines.",
          ] },
        ],
      },
      {
        title: "Tests négatifs",
        blocks: [
          { type: "list", items: [
            "Signature absente, invalide ou calculée sur un body transformé.",
            "Événement rejoué plusieurs fois et livré dans le désordre.",
            "Montant ou devise différents de la commande.",
            "Commande déjà annulée, remboursée ou appartenant à un autre workspace.",
            "Timeout après attribution suivi d’un retry fournisseur.",
            "Mode sandbox avec configuration live et inversement." ,
          ] },
        ],
      },
      {
        title: "Paiements hors ligne",
        blocks: [
          { type: "paragraph", text: "SECURITY_OFFLINE_PAYMENTS_ENABLED reste false par défaut. Son activation exige une procédure de double contrôle, des preuves limitées, un rôle autorisé et une piste d’audit. Une référence bancaire ne doit pas être exposée dans les logs ou une réponse publique." },
        ],
      },
    ],
  },
  {
    slug: "api-automatisation-webhooks",
    group: "developper",
    number: "00",
    title: "API, automatisation et webhooks",
    lead: "Construire une intégration fiable avec les clés Avatawork, la sélection explicite du workspace, la pagination et des traitements idempotents.",
    readingTime: "18 min",
    keywords: ["api", "automation", "webhooks", "pagination", "cursor", "idempotency", "openapi", "rate limit"],
    sections: [
      {
        title: "Authentifier une intégration",
        blocks: [
          { type: "code", label: "Requête type", code: "curl -H \"X-Api-Key: <cle-utilisateur-avatawork>\" \\\n  -H \"X-Workspace-Id: <uuid-workspace>\" \\\n  -H \"Accept: application/json\" \\\n  https://app.example.com/api/..." },
          { type: "paragraph", text: "La clé identifie un utilisateur. X-Workspace-Id sélectionne un espace auquel cet utilisateur appartient ; il ne crée pas l’appartenance. L’autorisation finale reste appliquée ressource par ressource." },
          { type: "callout", kind: "danger", title: "Jamais dans la query string", text: "Les URLs sont copiées dans historiques, proxies, analytics et logs. Envoyez la clé dans son header, sur HTTPS, et prévoyez rotation/révocation." },
        ],
      },
      {
        title: "Lire les contrats",
        blocks: [
          { type: "table", headers: ["Contrat", "Portée"], rows: [
            ["docs/openapi.json", "API utilisateur"],
            ["docs/admin-openapi.json", "API administration"],
          ] },
          { type: "paragraph", text: "Le code reste la source d’exécution et OpenAPI le contrat publié. Toute nouvelle route ou modification de payload doit mettre à jour le bon document et passer php bin/sync-openapi-routes.php --check." },
        ],
      },
      {
        title: "Pagination et concurrence",
        blocks: [
          { type: "list", items: [
            "Respecter la limite par défaut et le maximum documenté.",
            "Traiter next_cursor comme opaque ; ne pas le reconstruire côté client.",
            "Continuer tant que has_more=true et qu’un curseur non nul est fourni.",
            "Dédupliquer par identifiant si des écritures concurrentes déplacent une frontière de page.",
            "Annuler une requête dont la réponse n’est plus pertinente dans l’interface." ,
          ] },
        ],
      },
      {
        title: "Écritures idempotentes",
        blocks: [
          { type: "paragraph", text: "Une automatisation doit pouvoir distinguer une absence de réponse d’un échec métier. Pour toute opération coûteuse ou externe, utilisez une clé métier stable, relisez l’état après timeout et évitez de rejouer aveuglément un POST." },
          { type: "table", headers: ["Code", "Interprétation"], rows: [
            ["400/422", "Entrée invalide : corriger avant retry"],
            ["401", "Clé absente, invalide ou expirée"],
            ["403", "Action interdite sur le périmètre courant"],
            ["404", "Ressource absente ou volontairement non visible"],
            ["409", "Conflit d’état ou opération déjà appliquée"],
            ["429", "Attendre selon la politique de rate limit"],
            ["5xx/timeout", "État inconnu : relire avant de rejouer"],
          ] },
        ],
      },
      {
        title: "Webhooks sortants ou entrants",
        blocks: [
          { type: "list", items: [
            "Signer le corps exact avec un secret versionné.",
            "Inclure identifiant d’événement, type, date et version de schéma.",
            "Récepteur : vérifier signature, fenêtre temporelle et replay avant traitement.",
            "Émetteur : retry borné avec backoff et même identifiant d’événement.",
            "Ne pas envoyer un objet complet si un identifiant et une lecture API autorisée suffisent.",
            "Désactiver les webhooks fournisseur derrière leur garde tant que la matrice négative n’est pas validée." ,
          ] },
        ],
      },
    ],
  },
];
