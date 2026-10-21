# ERPNext/Frappe comme socle d'un SaaS multi-clients branché à Portia par MCP : API, IA, multi-instances, licences, sécurité, pérennité (état au 19/10/2026)

Note de méthode : recherche faite le 19/10/2026 avec 15 recherches ou lectures de pages. Les pages GitHub lues ne donnaient pas les dates des derniers commits. Les éléments Perfex CRM viennent de la consigne et n'ont pas été revérifiés ici. Ils sont marqués « (consigne) ».

## 1. API REST Frappe : couverture, authentification par utilisateur, respect des droits, configuration à chaud (DocTypes, champs, workflows)

### Takeaway
Frappe crée automatiquement une API REST CRUD pour chaque DocType. Elle accepte une clé API par utilisateur, OAuth2 ou une session, et applique les rôles de l'utilisateur qui appelle. Les objets de configuration (Custom Field, Property Setter, DocType, Workflow) sont eux-mêmes des DocTypes. Un agent peut donc en principe les créer par l'API, mais la documentation officielle ne le montre pas noir sur blanc.

### Cited Findings
- Chaque DocType reçoit automatiquement des points d'accès REST. `/api/resource/:doctype` gère la liste, la création, la lecture, la mise à jour et la suppression. La liste accepte des filtres, le choix des champs, le tri et la pagination. `/api/method/<chemin>` appelle les méthodes Python déclarées publiques (« whitelisted ») ; un POST valide la transaction automatiquement. `/api/method/upload_file` reçoit les fichiers. — [Frappe docs, REST API](https://docs.frappe.io/framework/user/en/api/rest)
- Trois modes d'authentification :
  - une paire clé/secret propre à chaque utilisateur, générée dans ses réglages (onglet API Access), envoyée en `Authorization: token api_key:api_secret` ;
  - une session ouverte par `/api/method/login` ;
  - OAuth2, avec `Authorization: Bearer`.
  — [Frappe docs, REST API](https://docs.frappe.io/framework/user/en/api/rest)
- Les droits suivent l'utilisateur. Une requête signée par clé est enregistrée au nom de l'utilisateur qui a créé la clé, et « roles will be checked against this user ». — [Frappe docs, REST API](https://docs.frappe.io/framework/user/en/api/rest)
- Personnalisation par l'API, selon le forum (non officiel) :
  - un nouveau champ est stocké comme un document Custom Field, la modification d'un champ existant comme un Property Setter ;
  - il « suffit » donc de créer ces documents pour personnaliser un formulaire, via `POST /api/resource/Custom%20Field`.
  — [Forum Frappe, Customize form via REST](https://discuss.frappe.io/t/customize-form-via-rest-api-call/24829) ; [Forum, custom fields via REST](https://discuss.frappe.io/t/can-i-add-custom-fields-to-doctypes-using-the-rest-api/104568)
- Je n'ai trouvé aucun exemple officiel de création de Custom Field ou de Property Setter par l'API. Un utilisateur rapporte aussi qu'un champ ajouté par l'interface n'apparaissait pas dans les réponses de l'API (cas isolé). — [Forum, synthèse de recherche](https://discuss.frappe.io/t/can-i-add-custom-fields-to-doctypes-using-the-rest-api/104568)
- Frappe a renforcé OAuth2 (modification frappe#33188). Le serveur MCP officiel s'en sert quand la version de Frappe l'inclut ; sinon, il faut enregistrer le client OAuth à la main. — [GitHub frappe/mcp](https://github.com/frappe/mcp)

### Inferences
- L'architecture demandée (un admin connecte l'ERP, chaque utilisateur garde les droits que l'ERP lui donne) colle au modèle Frappe : un jeton par utilisateur via OAuth2, et l'ERP applique lui-même les rôles. Avec Perfex, il faudrait réimplémenter les droits dans un module REST tiers.
- Comme DocType, Custom Field, Property Setter, Workflow et Role sont tous des DocTypes, l'agent de Portia peut configurer l'ERP avec un compte System Manager. Ce sont des appels CRUD ordinaires, sans code Python ni redéploiement. C'est ce que permet le modèle de données, mais je ne l'ai pas testé ici. À prouver sur un site de test avant de s'engager.
- Les DocTypes « custom » créés par l'interface ou l'API sont stockés en base, sans fichier d'application. Ils survivent donc a priori aux montées de version. C'est une inférence, non vérifiée ici.

### Gaps
- Je n'ai pas vérifié d'API v2 (`/api/v2`) ni ce qu'elle change ; la page lue n'en parle pas.
- Pas d'exemple officiel d'un corps de requête Custom Field, Property Setter ou Workflow.
- Les limites de débit de l'API sur Frappe Cloud n'ont pas été trouvées.

## 2. Serveurs MCP pour Frappe/ERPNext (officiel et communauté) et fonctions IA de Frappe en 2026

### Takeaway
Il existe un MCP officiel, `frappe/mcp`, mais c'est une bibliothèque pour construire son propre serveur, déclarée « highly experimental ». Le plus abouti est Frappe Assistant Core, un projet communautaire sous licence AGPL-3.0, sans outil de modification du schéma. Rien de tout cela n'égale un produit stable. En 2026, l'IA « native » de Frappe reste surtout au stade de l'annonce.

### Cited Findings
- **frappe/mcp (officiel, Frappe Technologies)**
  - Chiffres : 170 étoiles, 60 forks, 33 commits ; licence MIT.
  - Ce que c'est : une bibliothèque qui fait d'une application Frappe un serveur MCP (transport Streamable HTTP, en WSGI, sans le SDK Python officiel).
  - Ce qu'elle expose : uniquement des Tools (pas de resources, pas de prompts). Authentification OAuth2.
  - Statut : « highly experimental state », avec des changements cassants possibles sans préavis.
  — [GitHub frappe/mcp](https://github.com/frappe/mcp) ; [Glama, Frappe MCP](https://glama.ai/mcp/servers/frappe/mcp)
- **Frappe Assistant Core (buildswithpaul)**
  - Chiffres : 325 étoiles, 198 forks, 694 commits ; licence AGPL-3.0, avec une double licence possible sur demande.
  - Outils : 22 à 24 selon le README (CRUD, recherche, rapports, workflows et validations, lecture du schéma, analyses, fichiers, tableaux de bord).
  - Sécurité : OAuth 2.0 avec PKCE, chaque appel limité aux rôles de l'utilisateur, journal d'audit.
  - Schéma : lecture seule (`get_doctype_info`) ; aucun outil documenté pour créer des DocTypes ou des Custom Fields.
  - Compatibilité : Frappe v15/v16, Python 3.10+.
  — [GitHub Frappe_Assistant_Core](https://github.com/buildswithpaul/Frappe_Assistant_Core)
- **Autres serveurs communautaires**
  - Casys-AI mcp-erpnext : annoncé en février 2026 avec 120 outils, puis 97 dans une mise à jour du même fil. — [Forum Frappe](https://discuss.frappe.io/t/mcp-server-for-erpnext-120-tools-to-connect-ai-agents-to-your-erp/161198)
  - Frappe API MCP (Kiwi.com) : un seul outil HTTP générique, fiche du 05/03/2026. — [PulseMCP](https://www.pulsemcp.com/servers/danielsebastianc-frappe-api)
  - DannyFiallo/mcp-frappe : app Frappe, écritures soumises à aperçu puis confirmation, testée sur Frappe 15.96.0 / ERPNext 15.96.1. — [Glama](https://glama.ai/mcp/servers/DannyFiallo030503/mcp-frappe)
  - Codenetic frappe-js-mcp-server. — [Glama](https://glama.ai/mcp/servers/Codenetic-tech/frappe-js-mcp-server)
  - Frappe Dev MCP (SajmustafaKe) : crée des DocTypes et lance des commandes bench ; 2 étoiles, aucune sécurité documentée. — [PulseMCP](https://www.pulsemcp.com/servers/sajmustafake-frappe-dev) ; [mcp.pub](https://mcp.pub/servers/frappe-erpnext-mcp-server/)
- **Frappeverse, Mumbai, 21-22/08/2026** (source : récit d'un tiers, Crator)
  - Rushabh Mehta présente une « AI awakening » ; principe affiché : l'agent rédige, l'humain termine.
  - Annonces : **Flow** (moteur d'agents qui respecte les permissions Frappe, seule une petite version est sur GitHub) ; **frappectl** (outil en ligne de commande pour qu'un agent pilote un site, expérimental) ; **Grove** (plateforme d'inférence, non sortie) ; **Studio** et l'assistant IA de **Builder** (montrés, non publiés).
  - Le MCP n'est pas cité dans ce récit.
  — [Crator, récapitulatif Frappeverse 2026](https://www.cratorlabs.ai/blog/frappeverse-mumbai-2026-recap)
- Un comparatif d'un vendeur tiers affirme que le cœur d'ERPNext n'embarque aucune IA native en 2026. Il existe en revanche des apps tierces (changAI, Noviz, ERPSmith, FlowAgent). — [ERPClaw, comparatif 2026](https://www.erpclaw.ai/blog/erpnext-ai-ecosystem-2026-comparison/) ; [Forum, changAI](https://discuss.frappe.io/t/announcing-the-launch-of-the-changai-the-ai-agent-for-erpnext/161720)

### Inferences
- Pour Portia, le plus sûr est de ne dépendre d'aucun serveur MCP tiers. Deux options :
  - (a) écrire une petite app Frappe maison avec la bibliothèque officielle `frappe/mcp` (licence MIT, OAuth2 natif), qui exposerait aussi les outils de configuration (Custom Field, Workflow, Role) ;
  - (b) parler MCP côté Portia et appeler l'API REST de l'ERP.
- Frappe Assistant Core est sous AGPL-3.0. L'installer sur des instances clients servies par le réseau entraîne une obligation de publier le code source de toute version modifiée. Il faut acheter la double licence ou ne pas le modifier.
- Perfex (consigne) n'a de MCP que par le module REST tiers de Themesic. Frappe a au moins une base officielle et plusieurs projets actifs, ce qui le place nettement devant.

### Gaps
- Les dates des derniers commits de frappe/mcp et de Frappe Assistant Core n'apparaissaient pas sur les pages lues.
- Je n'ai trouvé aucune annonce officielle (frappe.io) d'un serveur MCP intégré à ERPNext v16.
- La sortie de Flow n'a pas de date.

## 3. Multi-instances : bench multi-sites, création automatique de sites, Frappe Cloud (partenaires, revente, marque blanche), coût par site

### Takeaway
Frappe Cloud fait déjà tourner environ 30 000 sites. Un site d'entrée coûte dès 5 $/mois, un serveur dès 40 $/mois. Frappe paie des incitations aux partenaires qui revendent son hébergement, mais je n'ai trouvé aucun programme de marque blanche publié. Frappe a annoncé sa propre transition : bench archivé, Frappe Cloud V2 avec une machine virtuelle par client prévu pour janvier 2027.

### Cited Findings
- Frappe Cloud facture à la puissance de calcul, pas à l'utilisateur. Plans de site dès 5 $/mois (410 ₹) ; plans serveur, chacun une machine virtuelle pouvant accueillir plusieurs sites, dès 40 $/mois (3 600 ₹). — [Frappe Cloud pricing](https://frappe.io/cloud/pricing) ; [Docs pricing](https://docs.frappe.io/customer-guide/pricing/frappe-cloud-pricing)
- Un autre extrait de la documentation de recherche cite un départ des serveurs à 20 $/mois. Les sources ne concordent pas : 40 $ sur la page tarifaire actuelle, 20 $ dans un extrait de la documentation. — [Docs pricing](https://docs.frappe.io/customer-guide/pricing/frappe-cloud-pricing.md)
- Partenaires, d'après un article de 2022 :
  - incitations pour revendre l'hébergement et le support de Frappe ;
  - une console partenaire pour suivre les crédits ;
  - formation et certification obligatoires ;
  - environ 40 % des sites Frappe Cloud étaient alors des sites de partenaires ;
  - aucune marge chiffrée, rien sur la marque blanche.
  — [Frappe blog, partnership models (19/08/2022)](https://frappe.io/blog/community/evolution-of-frappe-partnership-models-and-benefits)
- Frappeverse 2026 :
  - environ 30 000 sites et environ 2 000 déploiements par jour sur Frappe Cloud ;
  - environ 90 % des pannes viennent des bases de données, dont plus de 60 % liées au partage de serveurs entre clients ;
  - Frappe Cloud V2 donnera une machine virtuelle à chaque client (composants Pilot, Atlas, Central), cible janvier 2027 ;
  - Pilot remplace bench, peut être auto-hébergé et consomme environ 40-45 Mo de mémoire ;
  - « Bench: officially archived ».
  — [Crator, récapitulatif Frappeverse 2026](https://www.cratorlabs.ai/blog/frappeverse-mumbai-2026-recap) (source tierce, à confirmer sur le GitHub de Frappe)

### Inferences
- Modèle « une instance par client » : techniquement, Frappe prévoit plusieurs sites par serveur, chacun avec sa propre base. C'est fait pour ça.
- Deux voies pour Portia :
  - (a) revendre Frappe Cloud comme partenaire : hébergement, sauvegardes et mises à jour gérés par Frappe, mais sans marque blanche confirmée et avec le nom de Frappe visible ;
  - (b) auto-héberger plusieurs sites sur des VPS avec bench, puis Pilot.
- Ordre de grandeur pour l'option (b) : un serveur de 4 à 8 Go peut porter plusieurs petits sites. Ce chiffre n'est pas sourcé ici et reste à mesurer.
- Le passage annoncé bench → Pilot / Frappe Cloud V2 est une instabilité d'exploitation à anticiper en 2027. Par ailleurs, la statistique sur les pannes est un aveu de Frappe : beaucoup de sites qui partagent le même serveur posent de vrais problèmes de fiabilité.

### Gaps
- CPU, mémoire et stockage par plan de site ne sont pas lisibles sur la page tarifaire.
- Je n'ai trouvé ni grille de remises partenaire, ni conditions de marque blanche, ni API de revente publique. L'existence d'une API côté Frappe Cloud (projet open source « press ») vient de ma mémoire, non revérifiée.
- Le coût mémoire et CPU réel d'un site ERPNext auto-hébergé n'a pas été trouvé dans une source fiable.
- L'archivage de bench est rapporté par un tiers et n'a pas été vu sur github.com/frappe/bench.

## 4. Licences : Frappe MIT, ERPNext GPLv3, HRMS GPLv3 ; conséquences pour un SaaS ; marque « ERPNext »

### Takeaway
ERPNext est sous GPLv3. Ce n'est pas l'AGPL : servir ERPNext en SaaS n'oblige donc pas à publier les modifications tant qu'on ne distribue pas le logiciel. En revanche, le nom et le logo « ERPNext » sont des marques de Frappe Technologies. Ils ne peuvent figurer ni dans un nom de produit, ni dans un domaine, ni dans la publicité sans autorisation.

### Cited Findings
- Code d'ERPNext sous GPL v3, documentation sous CC-BY-SA-3.0 ; copyright Frappe Technologies Pvt Ltd et contributeurs. — [frappe.io, license-trademark](https://frappe.io/erpnext/license-trademark)
- Le dépôt frappe/erpnext affiche la licence GPL-3.0. — [GitHub frappe/erpnext](https://github.com/frappe/erpnext)
- Bibliothèque frappe/mcp sous MIT. — [GitHub frappe/mcp](https://github.com/frappe/mcp)
- Règles de marque :
  - « Permission from Frappe is required to use the ERPNext name or logo » dans un nom de produit, de service, de domaine ou de société ;
  - une entreprise peut dire qu'elle propose des services ERPNext, mais pas en faire son nom ;
  - jamais dans un nom de domaine, jamais en publicité (AdWords compris) ;
  - aucune affiliation sous-entendue.
  — [frappe.io, license-trademark](https://frappe.io/erpnext/license-trademark) ; [Frappe blog, IP protection](https://frappe.io/blog/legal/protection-of-our-intellectual-property)
- La page ne parle pas explicitement de marque blanche. — [frappe.io, license-trademark](https://frappe.io/erpnext/license-trademark)
- Frappe Assistant Core est sous AGPL-3.0. — [GitHub Frappe_Assistant_Core](https://github.com/buildswithpaul/Frappe_Assistant_Core)

### Inferences
- Coût de licence par client : zéro, contre 385 $ par client et par installation, pour chaque auteur de module, chez Perfex (consigne). Sur 50 clients, cela représente au moins 19 250 $ de licences Perfex pour le seul cœur.
- Le SaaS reste possible sous GPLv3. Si Portia livre un jour le code chez un client (installation chez lui), les apps Frappe dérivées d'ERPNext devront être publiées sous GPLv3. Le code Symfony de Portia, qui ne parle à l'ERP que par HTTP/MCP, n'est a priori pas « dérivé ». C'est une interprétation courante, pas un avis juridique.
- Présentation commerciale : l'offre doit porter un nom Portia (par exemple « Portia ERP, basé sur ERPNext » dans la description) et jamais « ERPNext » dans le nom ni dans un domaine. Retirer la marque de l'interface semble permis par la GPL, mais ce point est à confirmer avec Frappe.

### Gaps
- Je n'ai pas lu le fichier de licence du dépôt frappe/hrms ; GPLv3 est probable mais non confirmé ici.
- La licence MIT du framework Frappe n'a pas été revérifiée sur le dépôt frappe/frappe pendant cette recherche.
- Aucune position officielle de Frappe sur le rebranding d'une offre SaaS.

## 5. Pérennité : financement et taille de Frappe, rythme des versions, activité GitHub, communauté, partenaires, marketplace

### Takeaway
L'éditeur est rentable et peu financé (un seul tour connu de 1,35 M$, apporté par Rainmatter/Zerodha en 2020). Le projet est très suivi (40 300 étoiles sur ERPNext). Il sort une version majeure environ tous les deux ans, avec une politique de support publiée. Points faibles : pas de version à support long (LTS), des changements cassants entre versions majeures, et une transition d'outillage annoncée pour 2027.

### Cited Findings
- Rainmatter, le fonds de Zerodha, a investi 10 crore INR (environ 1,35 M$). D'après un agrégateur, c'est un tour d'amorçage daté du 04/12/2020 et le seul connu. Plus de 5 000 clients à l'époque. — [Inc42](https://inc42.com/?p=233991) ; [Forum Frappe](https://discuss.frappe.io/t/zerodha-1-35m-investment-rs-10cr-into-frappe-technologies-is-amazing-news-for-the-community/68353) ; [TheCompanyCheck](https://www.thecompanycheck.com/company/b/frappé-technologies/lbt4lqwzliwvmeorr)
- frappe/erpnext : 40 300 étoiles, 13 200 forks. — [GitHub frappe/erpnext](https://github.com/frappe/erpnext)
- Versions :
  - v15 sortie en octobre 2023 — [Forum, Frappeverse confused](https://discuss.frappe.io/t/frappeverse-2026-has-left-me-confused/164673) ;
  - v16 prévue au 06/12/2025, puis repoussée au 12/01/2026 — [Forum, v16 release dates](https://discuss.frappe.io/t/erpnext-hrms-frappe-framework-v16-release-dates/156349) ;
  - dernière version stable selon Wikipédia : v16.32.3 du 18/08/2026, soit environ 32 versions correctives en 7 mois — [Wikipedia ERPNext](https://en.wikipedia.org/wiki/ERPNext).
- Fin de support : v14 le 31/01/2026, v15 fin 2027 (prévue), v16 fin 2029 (prévue). — [frappe.io/support-versions](https://frappe.io/support-versions) ; [Forum, v14 EOL](https://discuss.frappe.io/t/reminder-erpnext-v14-has-reached-end-of-life/160084)
- Frappeverse 2026 : environ 2 500 tickets GitHub fermés en un an, couverture de tests d'environ 87 % sur ERPNext et 77 % sur le framework, 34 langues, des apps pays pour 14 marchés, environ 40 % des sites Frappe Cloud gérés par des partenaires (chiffre de 2022). — [Crator](https://www.cratorlabs.ai/blog/frappeverse-mumbai-2026-recap) ; [Frappe blog 2022](https://frappe.io/blog/community/evolution-of-frappe-partnership-models-and-benefits)
- Forum, après Frappeverse 2026 :
  - demandes d'utilisateurs : une version LTS (« PLEASE, PLEASE, consider an LTS model! »), et moins de changements cassants (fonctions publiques modifiées qui cassent les apps maison) ;
  - réponses de l'équipe Frappe (nikkothari22) : la v15 reçoit toujours des correctifs de sécurité ; les changements de l'interface Desk sont reportés à la v17, en développement, sans date ; une LTS mérite discussion, sans engagement.
  — [Forum, Frappeverse 2026 has left me confused](https://discuss.frappe.io/t/frappeverse-2026-has-left-me-confused/164673)

### Inferences
- L'éditeur a gardé son indépendance sans lever de gros fonds, et une large communauté peut maintenir un fork sous GPL. Le risque de disparition est donc faible. En face, Perfex (consigne) dépend d'un seul auteur, sur CodeIgniter 3, un framework en fin de vie.
- Le vrai risque est ailleurs : au rythme d'une version majeure tous les deux ans, avec des changements cassants, chaque app Portia installée sur Frappe devra être migrée tous les deux ans. Prévoir le budget correspondant.

### Gaps
- Effectif de Frappe Technologies : introuvable (« Not available » chez l'agrégateur).
- Nombre d'apps sur la marketplace Frappe Cloud : introuvable.
- Nombre de partenaires certifiés : introuvable.
- Chiffre d'affaires de Frappe : non trouvé.

## 6. Historique de sécurité : CVE Frappe/ERPNext 2024-2026 et délais de correction

### Takeaway
Frappe publie régulièrement des avis de sécurité, avec des correctifs livrés à la fois sur la branche en cours et sur la précédente. Entre 2025 et 2026, plusieurs failles graves ont été publiées : exécution de code à distance, injection SQL, contrôle d'accès manquant sur l'API des DocTypes. Ce dernier point touche directement un usage par agent IA.

### Cited Findings
Toutes ces CVE ont été corrigées par une montée de version.

| CVE | Date | Nature | Versions corrigées | Sources |
|---|---|---|---|---|
| CVE-2025-30213 | mars 2025 | Exécution de code à distance par création de documents, sans contournement possible | 14.91.0, 15.52.0 | [cvelogic](https://www.cvelogic.com/cve/CVE-2025-30213) |
| CVE-2025-30214 | mars 2025 | Prise de contrôle de compte par fuite d'information | 14.89.0, 15.51.0 | [GCVE](https://db.gcve.eu/vuln/cve-2025-30214) |
| CVE-2025-58375 | sept. 2025 | Injection SQL, CVSS 8.1 | 14.96.10, 15.72.0 | [CERT.hr](https://cve.cert.hr/cve/CVE-2025-58375) |
| CVE-2025-66205 | déc. 2025 | Injection SQL | 15.86.0, 14.99.2 | [cvelogic](https://www.cvelogic.com/cve/CVE-2025-66205) |
| CVE-2025-66206 | déc. 2025 | Lecture de fichiers du serveur ; Frappe Cloud et les installations derrière nginx non touchés | — | [GCVE](https://db.gcve.eu/vuln/cve-2025-66206) |
| CVE-2025-68929 | déc. 2025 | Exécution de code à distance par injection de gabarit (SSTI), 9.1 selon un agrégateur | 14.99.6, 15.88.1 | [GCVE](https://db.gcve.eu/vuln/CVE-2025-68929) |
| CVE-2025-68953 | janv. 2026 | Accès à des chemins de fichiers interdits | 14.99.6, 15.88.1 | [cvelogic](https://www.cvelogic.com/cve/CVE-2025-68953) |
| CVE-2026-25956 | févr. 2026 | XSS et redirection ouverte à l'inscription | 14.99.14, 15.94.0 | [cvelogic](https://www.cvelogic.com/cve/CVE-2026-25956) |
| CVE-2026-39351 | publiée le 07/04/2026, modifiée le 24/07/2026 | Contrôle d'accès manquant (CWE-862) sur l'API des DocTypes ; CVSS 9.1 (v3.1) ou 6.9 (v4.0, CNA) ; une preuve d'exploitation publique ; avis GHSA-8ggw-hfr6-rw3x | 15.104.0, 16.14.0 | [NVD](https://nvd.nist.gov/vuln/detail/CVE-2026-39351) ; [cvefeed](https://cvefeed.io/vuln/detail/CVE-2026-39351) ; [MITRE](https://cveawg.mitre.org/api/cve/CVE-2026-39351) |
| CVE-2026-32954 (ERPNext) | mars 2026 | Injection SQL, 7.1 | — | Agrégateur ; résultat de recherche non ouvert, à vérifier |

- Politique de correctifs : chaque correctif part sur la version la plus haute touchée, puis il est reporté sur les versions majeures précédentes. — [frappe.io/support-versions](https://frappe.io/support-versions) (via les résultats de recherche)

### Inferences
- Les correctifs sortent en même temps sur v14 et v15, ce qui indique une réaction organisée. En revanche, CVE-2026-39351 touchait les versions 16.0.0-beta.1 à 16.13.x : la v16 est restée vulnérable sur ses premières versions correctives.
- Une flotte d'instances clients impose d'appliquer les versions correctives chaque semaine ou chaque mois, de façon automatique. C'est un coût d'exploitation à part entière.
- Pour Portia : ne jamais exposer le serveur applicatif Python (gunicorn) en direct. Garder nginx devant, ce qui neutralise CVE-2025-66206. Donner à l'agent un utilisateur dédié aux droits limités, et non System Manager, sauf pendant les phases de configuration.

### Gaps
- Les délais entre signalement et correctif ne sont pas publiés dans les sources lues ; seules les dates de publication sont connues.
- Je n'ai pas consulté la liste complète des avis de sécurité GitHub de frappe/frappe et frappe/erpnext. La liste ci-dessus n'est pas exhaustive.
- CVE 2024 : non couvertes, faute de temps.

## 7. Exploitation : pile technique (Python, MariaDB, Redis, Node) et difficulté des montées de version majeures

### Takeaway
Les montées de version majeures sont réputées délicates. La communauté conseille une nouvelle installation, puis une migration site par site avec des tests. Les apps maison cassent quand les fonctions internes changent. Frappe annonce en plus de remplacer son outillage d'exploitation : bench archivé au profit de Pilot.

### Cited Findings
- Pour passer de v15 à v16, un membre de la communauté recommande d'installer de zéro, de migrer chaque site séparément et de tester avant la bascule finale. Des questions sur PostgreSQL sont restées sans réponse. — [Forum, v16 release dates](https://discuss.frappe.io/t/erpnext-hrms-frappe-framework-v16-release-dates/156349)
- Des utilisateurs signalent des fonctionnalités retirées (flux de budget projet) et des fonctions publiques modifiées qui cassent les apps maison. Frappe répond que les changements cassants portent surtout sur des fonctions internes, des modifications directes de l'interface et des correctifs de sécurité, et promet des guides de migration à chaque version. — [Forum, Frappeverse confused](https://discuss.frappe.io/t/frappeverse-2026-has-left-me-confused/164673)
- Frappe Assistant Core demande Python 3.10+ ; Node 22.12+ n'est nécessaire que pour son interface de chat. — [GitHub Frappe_Assistant_Core](https://github.com/buildswithpaul/Frappe_Assistant_Core)
- Bench est « officially archived », remplacé par Pilot (environ 40-45 Mo de mémoire) ; Frappe Cloud V2 prévu pour janvier 2027. — [Crator](https://www.cratorlabs.ai/blog/frappeverse-mumbai-2026-recap)

### Inferences
- La pile Frappe (Python, MariaDB ou PostgreSQL, Redis, Node pour construire l'interface, gunicorn et workers derrière nginx) est connue, mais non sourcée ici. Elle est totalement différente de celle de Portia (PHP/Symfony). Une équipe PHP devra donc apprendre une deuxième pile.
- Pour limiter la casse lors des montées de version : mettre la configuration faite par l'agent dans des Custom Fields, des Property Setters et des DocTypes « custom » enregistrés en base, plutôt que dans du code Python. Ce sont en principe les éléments les plus stables d'une version à l'autre.

### Gaps
- La liste officielle des composants requis et de leurs versions pour v16 (Python, MariaDB, Node, Redis) n'a pas été lue.
- Aucun chiffre de durée ou de coût d'une montée de version v15 → v16 sur une flotte de sites.
- Pilot n'a pas été vérifié dans un dépôt officiel, et son impact sur l'auto-hébergement est inconnu.
- Je n'ai pas comparé la sécurité ni le coût d'exploitation de Perfex : hors du périmètre lu ; les éléments Perfex viennent de la consigne.
