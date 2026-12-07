# Fournisseurs externes

Tous les services tiers qu'Avatawork appelle ou fait charger par le
navigateur (US-130, US-131). La liste a été établie par lecture du code le
30/09/2026 et un test la garde alignée sur le code ; les preuves sont dans
le [dossier de remédiation](../audit/remediation/US-130-external-suppliers.md).

Documents liés : [configuration et intégrations](CONFIGURATION-AND-INTEGRATIONS.md),
[continuité par service](../infrastructure/SERVICE_CONTINUITY.md),
[contrats à récupérer](../audit/remediation/US-133-supplier-contracts-request.md).

Un fournisseur, ici, est une société dont le service est appelé par
Internet. Une bibliothèque installée dans l'image n'en est pas un : elle
relève de l'[inventaire des licences](../legal/OPEN_SOURCE_INVENTORY.md).

## 1. Ce que le code montre

| Constat | Détail |
| --- | --- |
| Nombre de fournisseurs | 41 : les 19 de la fiche d'audit, et 22 autres |
| Où sont les clés | **aucune clé de fournisseur n'est une variable d'environnement.** Elles sont saisies dans l'administration et stockées en base, chiffrées par le trousseau `BYOK_KEK_KEYRING` |
| Clés apportées par un espace de travail | OpenAI et Anthropic seulement |
| Repli automatique d'un fournisseur vers un autre | kie.ai vers FalAI pour les images et vidéos qu'il sert, et kie.ai vers OpenRouter pour Claude Opus/Sonnet/Haiku 5.5, GPT 6.1 Sol et Grok 4.7, tant qu'aucun mot n'est sorti (06/12) |
| Relances automatiques | OpenAI sur limite de débit, trois fois au plus ; une relance de flux sur les serveurs compatibles OpenAI |
| Délai d'attente des appels sortants | 120 secondes sans réponse, 600 secondes au total, communs à tous ; réglables par `OUTBOUND_HTTP_IDLE_TIMEOUT` et `OUTBOUND_HTTP_MAX_DURATION` |
| Appels vers l'éditeur d'origine du logiciel | aucun : ni contrôle de licence, ni mise à jour, ni télémétrie |
| Indispensable au produit | une base, et au moins un modèle de langage configuré ; tout le reste est optionnel |

Les colonnes « coût » et « DPA » ne sont pas remplies : ces informations ne
sont pas dans le code. Elles sont à obtenir du vendeur (US-133). La
criticité est une appréciation technique, à valider par l'acquéreur.

| Criticité | Sens |
| --- | --- |
| Critique | sans lui, une fonction centrale ou l'accès au produit s'arrête |
| Importante | une fonction vendue s'arrête, le reste fonctionne |
| Secondaire | confort, mesure ou fonction annexe |

## 2. Modèles de langage

| Fournisseur | Usage | Module | Configuration | Criticité | Si indisponible | Repli possible | Plan de remplacement | Documentation |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| OpenAI | LLM, image, vidéo, voix, transcription, embeddings, modération | `src/Ai/Infrastructure/Services/OpenAi/` | `option.openai.api_secret_key`, `webhook_secret`, `custom_keys_enabled` ; clé d'espace possible | **Critique** | génération en échec avec message ; crédits rendus ; **transcription et modération arrêtées** | LLM : oui, par choix de modèle ; transcription et modération : non | affecter d'autres modèles aux plans ; développer un second fournisseur de transcription | platform.openai.com/docs |
| Anthropic | LLM | `Services/Anthropic/` | `option.anthropic.api_key`, `custom_keys_enabled` ; clé d'espace possible | Critique si ses modèles sont ceux des plans | génération en échec avec message ; crédits rendus | oui, par choix de modèle | affecter d'autres modèles aux plans | platform.claude.com/docs |
| xAI | LLM, image, vidéo | `Services/xAi/` | `option.xai.api_key`, `webhook_secret` | Importante | génération en échec ; crédits rendus | oui, par choix de modèle | autres modèles ; FalAI pour l'image et la vidéo | docs.x.ai |
| Cohere | LLM | `Services/Cohere/` | `option.cohere.api_key` | Secondaire | génération en échec | oui, par choix de modèle | autres modèles | docs.cohere.com |
| OpenRouter et serveurs compatibles OpenAI | LLM, reclassement | `Services/Custom/` | serveur, clé et en-têtes dans `config/registry/registry.json`, chiffré | selon les modèles activés | génération en échec ; une relance de flux | oui, par choix de modèle | changer l'adresse du serveur | openrouter.ai/docs |
| Ollama, auto-hébergé | LLM, embeddings | `Services/Ollama/` | adresse du serveur dans le registre | selon l'usage | génération en échec | oui | autre serveur | ollama.com |

OpenRouter transmet à son tour les requêtes aux éditeurs des modèles : ce
sont des sous-traitants de second rang.

Défaut probable relevé à la lecture, non corrigé : le client Ollama lit
l'adresse du serveur à un emplacement du registre qui n'existe pas sous
cette forme ; il retomberait toujours sur `http://localhost:11434`. À
vérifier par un essai avant tout usage d'Ollama.

## 3. Image, vidéo, musique et voix

| Fournisseur | Usage | Module | Configuration | Criticité | Si indisponible | Repli possible | Plan de remplacement | Documentation |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| FalAI | image, vidéo, musique, voix ; moteur principal du studio visuel | `Services/FalAi/` | `option.falai.api_key` | **Importante** | génération relancée plus tard puis mise en échec après une heure ; crédits rendus | partiel : autres modèles d'image et de vidéo | réaffecter les modèles du studio ; développement si le modèle n'a pas d'équivalent | fal.ai/docs |
| kie.ai | revendeur non officiel, essayé avant FalAI pour Nano Banana Pro, Veo 3.1, Seedance 2.5 et GPT Image 2, et avant OpenRouter pour Claude 5.5, GPT 6.1 Sol et Grok 4.7 | `Services/Kie/` | `option.kie.api_key` ; images et vidéos : `config.kie` des fiches ; texte : `Kie/Text/TextModels.php` | Secondaire | FalAI ou OpenRouter reprend la même demande, sans que l'utilisateur le voie | oui, automatique | vider la clé : tout repart sur FalAI et OpenRouter | docs.kie.ai |
| Luma | image, vidéo | `Services/Luma/` | `option.luma.api_key` | Importante | entrées temporaires supprimées ; crédits rendus | oui, FalAI ou xAI | autres modèles vidéo | docs.lumalabs.ai |
| Stability AI | image | `Services/StabilityAi/` | `option.stabilityai.api_key` | Secondaire | échec ; crédits rendus | oui | autres modèles d'image | platform.stability.ai/docs |
| ClipDrop | image | `Services/Clipdrop/` | `option.clipdrop.api_key` | Secondaire | échec ; crédits rendus | oui | autres modèles d'image | clipdrop.co/apis |
| AI/ML API | musique | `Services/Aimlapi/` | `option.aimlapi.api_key` | Secondaire | échec | oui, FalAI | modèles musicaux de FalAI | docs.aimlapi.com |
| ElevenLabs | voix, isolation de voix | `Services/ElevenLabs/` | `option.elevenlabs.api_key` | Importante | crédits consommés seulement après succès | voix : oui ; **isolation de voix : non** | autres fournisseurs de voix ; développement pour l'isolation | elevenlabs.io/docs |
| Speechify | voix, clonage de voix | `Services/Speechify/` | `option.speechify.api_key` | Secondaire | échec | voix : oui | autres fournisseurs de voix | docs.sws.speechify.com |
| Google Cloud TTS | voix | `Services/Google/` | `option.gcp`, fichier de compte de service ; `GOOGLE_TTS_SAMPLE_BASE_URL` pour les extraits | Secondaire | désactivé sans configuration | oui | autres fournisseurs de voix | cloud.google.com/text-to-speech/docs |
| Azure Speech | voix | `Services/Azure/` | `option.azure.speech.api_key`, `region` | Secondaire | liste de voix vide | oui | autres fournisseurs de voix | learn.microsoft.com/azure/ai-services/speech-service |

Les médias de FalAI, Luma, xAI et AI/ML API ne sont téléchargés que si
`SECURITY_PROVIDER_REMOTE_ASSETS_ENABLED` est activé. La vidéo xAI et la
fin des vidéos OpenAI exigent `SECURITY_PROVIDER_WEBHOOKS_ENABLED`.

## 4. Recherche web et extraction

| Fournisseur | Usage | Module | Configuration | Criticité | Si indisponible | Repli possible | Plan de remplacement | Documentation |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Firecrawl | recherche, lecture, extraction, exploration de sites, veille web, import web des dossiers | `Services/WebResearch/` | `option.web_research.firecrawl.api_key`, `option.web_research.provider` | Importante | l'outil signale l'erreur au modèle ; la réponse continue sans le web | **non** : seul Firecrawl est branché | développer un second fournisseur derrière l'interface existante | docs.firecrawl.dev |
| Serper | recherche Google | `Services/Tools/GoogleSearch.php` | `option.serper.api_key` | Secondaire | l'outil signale l'erreur au modèle | partiel : recherche Firecrawl | activer l'outil de recherche Firecrawl | serper.dev |
| SearchAPI | détails et transcriptions YouTube | `Services/Tools/Youtube.php` | `option.searchapi.api_key` | Secondaire | l'outil signale l'erreur au modèle | non | développement | searchapi.io/docs |

L'application lit aussi directement des pages web quelconques, à la demande
d'un utilisateur, par un lecteur protégé contre les adresses internes. Ce
n'est pas un fournisseur, mais c'est un flux sortant.

## 5. Paiement

| Fournisseur | Usage | Module | Configuration | Criticité | Si indisponible | Repli possible | Plan de remplacement | Documentation |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Stripe | paiement par carte, abonnements | `src/Billing/Infrastructure/Payments/Gateways/Stripe/` | `option.stripe.*` : mode, clés secrètes et publiables de test et réelles, secrets de webhook, devise | **Critique** pour le chiffre d'affaires | paiement refusé avec message ; les comptes existants continuent | oui si une autre passerelle est activée ; pas de bascule automatique | activer PayPal ou Paystack ; les abonnements existants ne migrent pas d'une passerelle à l'autre | docs.stripe.com |
| PayPal | paiement, abonnements | `Gateways/PayPal/` | `option.paypal.*` : mode, identifiants, secrets et identifiants de webhook | Critique si c'est la passerelle active | idem | idem | idem | developer.paypal.com/docs |
| Paystack | paiement, abonnements | `packages/avatawork/paystack/` | `option.paystack.*` | Critique si c'est la passerelle active | idem | idem | idem | paystack.com/docs |

Virement bancaire et paiement manuel n'appellent aucun service ; ils
exigent `SECURITY_OFFLINE_PAYMENTS_ENABLED`.

## 6. Courriel, identité, anti-abus et données annexes

| Fournisseur | Usage | Module | Configuration | Criticité | Si indisponible | Repli possible | Plan de remplacement | Documentation |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Serveur SMTP, au choix de l'exploitant | tous les courriels : réinitialisation de mot de passe, vérification d'adresse, invitations | `src/Shared/Infrastructure/Bootstrappers/MailerBootstrapper.php`, `Email/EmailService.php` | `option.mail.transport`, `option.smtp.*`, `option.mail.from.*` | **Critique** | **l'échec est seulement journalisé : l'utilisateur n'est pas prévenu, rien n'est relancé** | oui : tout serveur SMTP | changer l'hôte SMTP dans l'administration | celle du prestataire retenu |
| Loops | synchronisation des contacts marketing | `packages/avatawork/loops/` | `option.loops.*` | Secondaire | erreur ignorée | sans objet | désactiver | loops.so/docs |
| Google, connexion | connexion par compte Google | `src/User/Infrastructure/SSO/` | `option.google.client_id`, `client_secret`, `is_sso_enabled` | Importante si proposée | cette connexion échoue ; la connexion par mot de passe reste | oui : mot de passe | sans objet | developers.google.com/identity |
| LinkedIn, connexion | connexion par compte LinkedIn | idem | `option.linkedin.*` | Secondaire | idem | oui | sans objet | learn.microsoft.com/linkedin |
| GitHub, connexion | connexion par compte GitHub | idem | `option.github.*` | Secondaire | idem | oui | sans objet | docs.github.com |
| Google reCAPTCHA | anti-robot sur connexion, inscription, récupération, commentaires publics | `src/User/Infrastructure/Services/Captcha/` | `option.recaptcha.is_enabled`, `site_key`, `secret_key` | **Critique s'il est activé** | **connexion et inscription bloquées** | désactiver le captcha dans l'administration, ce qui demande une session administrateur déjà ouverte | développer un second fournisseur de captcha | developers.google.com/recaptcha |
| freeipapi.com | pays et ville à l'inscription | `src/Shared/Infrastructure/IpService.php` | aucune : appel systématique, sans réglage | Secondaire | erreur ignorée, l'inscription continue | sans objet | retirer l'appel | freeipapi.com |
| currencyapi.com | taux de change | `src/Billing/Infrastructure/Currency/` | `option.currency.provider`, `option.currencyapi.api_key` | Secondaire | **le montant n'est pas converti** | fournisseur nul par défaut | autre source de taux, développement | currencyapi.com/docs |
| Stockage objet S3, au choix ; reporté après l'ouverture du 28/10 dans la version fusionnée | fichiers des utilisateurs | `src/Shared/Infrastructure/FileSystem/ObjectStorage/` | variables `STORAGE_DRIVER` et `S3_*` | **Critique** s'il est utilisé | fichiers inaccessibles ; `/health/ready` en échec | non | migration vers un autre bucket, procédure de STORAGE.md | celle du prestataire retenu |
| Bucket de sauvegarde S3, au choix | copie hors site des sauvegardes | `scripts/backup/`, `src/Shared/Infrastructure/Backup/` | variables `BACKUP_S3_*` | Importante | la sauvegarde alerte ; le jeu local est gardé | non | autre bucket | idem |
| Composio | connexion des Agents aux applications tierces (Gmail, etc.) | `src/Composio/` | clé dans l'administration | Secondaire | les outils des applications connectées sont indisponibles ; le chat continue | non | sans objet | docs.composio.dev |
| Microsoft Entra ID et Graph | connexion SSO, import SharePoint et OneDrive, base de connaissances | `src/Microsoft/` | connexion d'annuaire dans l'administration ; variables `MICROSOFT_*` | **Critique** si le SSO Microsoft est le seul mode de connexion | connexion SSO et imports en échec | mot de passe, s'il reste ouvert | sans objet | learn.microsoft.com/graph |
| Packagist | installation d'extensions depuis l'administration | `src/Plugin/` | aucune | Secondaire | installation impossible | sans objet | sans objet | packagist.org |

Facebook figure dans le code comme fournisseur de connexion mais n'est
jamais activé, volontairement.

## 7. Services chargés par le navigateur

Ces hôtes reçoivent au minimum l'adresse IP du visiteur.

| Hôte | Usage | Condition | Donnée supplémentaire |
| --- | --- | --- | --- |
| fonts.googleapis.com, fonts.gstatic.com | polices | **toutes les pages, toujours** | |
| www.gravatar.com | avatars | toujours | empreinte MD5 de l'adresse électronique |
| flagcdn.com | drapeaux | pages d'inscription, de profil, de voix | |
| www.openstreetmap.org | carte | page de compte, fiche utilisateur de l'administration | latitude et longitude |
| free.freeipapi.com | géolocalisation | mêmes pages | adresse IP |
| www.google.com/recaptcha | captcha | si activé | |
| js.stripe.com | paiement | page de paiement Stripe | |
| unpkg.com | documentation de l'API | page de documentation | |
| cdn.openai.com, stockage Azure, ElevenLabs | extraits de voix | pages de voix | |
| www.googletagmanager.com | mesure d'audience | `option.script_tags.gtm`, `ga` | |
| Intercom | messagerie | `option.script_tags.intercom` | nom, adresse, identifiant, espaces, plan |
| OneSignal | notifications | `option.onesignal` | identifiant de l'utilisateur |
| tout hôte | balises libres de l'administration | `option.script_tags.custom` | |

La politique de sécurité de contenu autorise toute source `https:` : elle
ne limite pas ces hôtes.

## 8. Données personnelles transmises

| Fournisseur | Données |
| --- | --- |
| Fournisseurs de modèles de langage | contenu des conversations, documents et images joints ; identifiant technique de l'utilisateur pour OpenAI et xAI |
| OpenAI, transcription | enregistrements audio |
| Fournisseurs d'image et de vidéo | consignes et images fournies ; Luma reçoit une adresse temporaire d'un fichier rendu public une heure |
| Fournisseurs de voix | texte à lire ; échantillons de voix ; Speechify reçoit l'adresse et le nom pour le consentement au clonage |
| Firecrawl, Serper, SearchAPI | requêtes de recherche et adresses de pages |
| Stripe | adresse électronique, nom, adresse postale de l'espace, identifiant |
| PayPal, Paystack | référence de commande ; adresse électronique pour Paystack |
| Loops | adresse électronique, nom, identifiant |
| Fournisseurs de connexion | jetons d'identité ; l'adresse IP part chez freeipapi à chaque inscription |
| Serveur SMTP | adresse électronique et contenu des messages |
| Gravatar | empreinte de l'adresse électronique |

Chacun de ces transferts demande un accord de traitement des données. Leur
existence n'est pas vérifiable dans le code : voir US-133.

## 9. Configuration des fournisseurs (US-131)

La fiche demande chaque variable de fournisseur dans `.env.example`. Le
code ne fonctionne pas ainsi : les clés sont des options en base.

| Où | Quoi | Comment la saisir |
| --- | --- | --- |
| Options en base, chiffrées | toutes les clés et secrets des fournisseurs, colonnes « Configuration » ci-dessus | pages de réglages de l'administration |
| Registre des modèles, chiffré | serveurs compatibles OpenAI et Ollama | `/admin/settings/llms` |
| Espace de travail, chiffré | clé OpenAI ou Anthropic de l'espace | réglages de l'espace, si l'option est ouverte |
| Variables d'environnement | stockage objet, sauvegardes, gardes de sécurité, trousseau de chiffrement | `.env`, documenté dans `.env.example` |

Variables d'environnement liées aux fournisseurs, toutes présentes et
décrites dans `.env.example`, sans valeur réelle :

| Variable | Rôle |
| --- | --- |
| `BYOK_KEK_KEYRING`, `BYOK_KEK_CURRENT_VERSION`, `BYOK_KEK_PROVIDER_CLASS` | trousseau qui chiffre les clés des fournisseurs en base ; sans lui, elles sont illisibles |
| `SECURITY_PROVIDER_WEBHOOKS_ENABLED` | ouvre les webhooks des fournisseurs d'IA |
| `SECURITY_PROVIDER_REMOTE_ASSETS_ENABLED` | autorise le téléchargement des médias produits par les fournisseurs |
| `SECURITY_PROVIDER_METADATA_WRITES_ENABLED` | autorise l'écriture de métadonnées reçues des fournisseurs |
| `SECURITY_LUMA_TEMP_INPUT_SWEEPER_ENABLED`, `SECURITY_LUMA_TEMP_INPUT_SWEEPER_MAX_STALENESS` | nettoyage des entrées temporaires confiées à Luma |
| `SECURITY_OFFLINE_PAYMENTS_ENABLED` | paiements hors ligne |
| `STORAGE_DRIVER`, `S3_*` | stockage objet |
| `BACKUP_S3_*` | bucket de sauvegarde |
| `GOOGLE_TTS_SAMPLE_BASE_URL` | hôte des extraits de voix Google |
| `BYOK_LEGACY_READ_ENABLED`, `OPTION_SECRET_LEGACY_READ_ENABLED`, `MODEL_REGISTRY_LEGACY_READ_ENABLED` | lecture transitoire d'anciens secrets non chiffrés, pendant une migration |
| `TRUSTED_PROXY_IPS` | détermine l'adresse IP du client, donc celle envoyée à freeipapi |

Un test vérifie que toute variable lue par le code figure dans
`.env.example`. Conséquence pour une reprise : les clés des fournisseurs
ne se retrouvent pas dans un fichier, mais dans la base, et elles ne se
déchiffrent qu'avec le trousseau.

## 10. Hôtes appelés par le serveur

Hôtes écrits dans le code PHP. Un test échoue si un hôte apparaît dans le
code sans figurer dans cette liste : un nouveau fournisseur ne peut pas
entrer sans être documenté.

| Fournisseur | Hôtes |
| --- | --- |
| OpenAI | `api.openai.com`, `cdn.openai.com` |
| Anthropic | `api.anthropic.com` |
| xAI | `api.x.ai` |
| Cohere | `api.cohere.com` |
| FalAI | `queue.fal.run`, `fal.run`, `rest.fal.ai`, `api.fal.ai` (solde et grille de prix) |
| kie.ai | `api.kie.ai` ; fichiers rendus sur `*.aiquickdraw.com`, `*.redpandaai.co` |
| OpenRouter | `openrouter.ai` (solde de crédits) |
| Luma | `api.lumalabs.ai` |
| Stability AI | `api.stability.ai` |
| ClipDrop | `clipdrop-api.co` |
| AI/ML API | `api.aimlapi.com` |
| ElevenLabs | `api.elevenlabs.io` |
| Speechify | `api.sws.speechify.com` |
| Firecrawl | `api.firecrawl.dev` |
| Serper | `google.serper.dev` |
| SearchAPI | `www.searchapi.io` |
| PayPal | `api-m.paypal.com`, `api-m.sandbox.paypal.com` |
| Paystack | `api.paystack.co` |
| Loops | `app.loops.so` |
| Google, connexion et reCAPTCHA | `accounts.google.com`, `oauth2.googleapis.com`, `www.googleapis.com`, `www.google.com` |
| LinkedIn | `www.linkedin.com`, `api.linkedin.com` |
| GitHub | `github.com`, `api.github.com` |
| freeipapi | `free.freeipapi.com` |
| currencyapi | `api.currencyapi.com` |
| Gravatar | `www.gravatar.com` |
| flagcdn | `flagcdn.com` |
| Composio | `backend.composio.dev` ; `logos.composio.dev` (logos des boîtes à outils, seule origine acceptée) |
| Microsoft Entra ID et Graph | `login.microsoftonline.com`, `graph.microsoft.com` |

Stripe, Google Cloud TTS et le stockage S3 sont appelés par leur
bibliothèque officielle : leurs hôtes ne sont pas écrits dans le code.
Azure Speech, OpenRouter et Ollama ont une adresse construite à partir de
la configuration.
