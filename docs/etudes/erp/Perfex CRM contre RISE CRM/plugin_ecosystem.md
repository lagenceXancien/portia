# Écosystème de modules : Perfex CRM contre RISE CRM (relevé du 19/10/2026)

Méthode : pages de recherche CodeCanyon et portfolios d'auteurs relevés le 19/10/2026 avec WebFetch, plus la documentation officielle des deux éditeurs. CodeCanyon affiche les ventes arrondies (« 1.7K ») et le nombre d'avis, pas la note moyenne. Le nombre de résultats d'une recherche n'est pas le nombre exact de modules : il compte aussi le produit principal, des bundles et parfois des articles sans rapport. Il faut le lire comme un ordre de grandeur.

## Taille et architecture des deux écosystèmes

### Takeaway
L'écosystème de Perfex est environ 3,5 fois plus large que celui de RISE (414 contre 114 résultats sur CodeCanyon) et plus vivant : de nombreux modules mis à jour en 2026, des ventes 10 à 15 fois supérieures sur les modules équivalents. Les deux éditeurs ont un système de modules ou de plugins basé sur CodeIgniter, avec hooks, et tous deux imposent la vente exclusive sur CodeCanyon. Aucun des deux n'a de place de marché officielle hors CodeCanyon.

### Cited Findings
- Recherche CodeCanyon « perfex » : 414 résultats. Le produit principal « Perfex - Powerful Open Source CRM » (auteur MSTdev) est à 89 $, 26K ventes, 1.5K avis, mis à jour le 14/03/2026 — [CodeCanyon search "perfex"](https://codecanyon.net/search/perfex)
- Recherche « perfex crm » : 411 résultats — [CodeCanyon search "perfex crm"](https://codecanyon.net/search/perfex%20crm)
- Recherche « rise crm » : 114 résultats ; « rise crm modules » : 72 résultats, dont 71 dans PHP Scripts — [CodeCanyon search "rise crm"](https://codecanyon.net/search/rise%20crm) ; [CodeCanyon search "rise crm modules"](https://codecanyon.net/search/rise%20crm%20modules)
- Le portfolio de fairsketch ne contient qu'un article : « RISE - Ultimate Project Manager & CRM », 89 $, 7 984 ventes, 553 notes, note d'auteur 4,89. On n'y trouve aucun plugin officiel ni application mobile de fairsketch — [fairsketch portfolio](https://codecanyon.net/user/fairsketch/portfolio)
- Architecture Perfex : modules CodeIgniter placés dans le dossier `modules/`, avec un fichier init du même nom que le dossier. Depuis la 2.3.0, le système de hooks est inspiré de WordPress (`add_action`, `add_filter`, `do_action`, `apply_filters`). La documentation des modules vaut à partir de la 2.3.2. L'auteur d'un module doit le maintenir lors des changements majeurs, et la vente se fait exclusivement sur CodeCanyon — [help.perfexcrm.com, Introduction to modules](https://help.perfexcrm.com/introduction-to-perfex-crm-modules/) ; [Action hooks](https://help.perfexcrm.com/action-hooks/)
- Architecture RISE : les plugins sont gérés nativement « depuis RISE 2.8 », et non depuis la 3.x comme le supposait la consigne. Ils contiennent hooks d'action et filtres, contrôleurs, modèles, vues, langues, config et helpers, et s'installent depuis Réglages > Plugins. La page d'introduction ne donne pas de référence des hooks. Vente exclusive sur CodeCanyon et interdiction de se présenter comme partenaire de fairsketch. Les plugins tiers ne sont ni développés ni supportés par fairsketch — [risedocs, Introduction of RISE plugins](https://risedocs.fairsketch.com/doc/view/48-introduction-of-rise-plugins) ; [risedocs, Install plugins](https://risedocs.fairsketch.com/doc/view/133-install-plugins)
- La liste « 3rd Party Plugins » de fairsketch (go.fairsketch.com/rise-plugins) redirige vers un lien d'affiliation Envato (1.envato.market) et non vers un catalogue propre — redirection 302 constatée le 19/10/2026 [go.fairsketch.com/rise-plugins](https://go.fairsketch.com/rise-plugins)
- Une liste communautaire de tous les hooks du cœur Perfex, version par version, existe sur GitHub (non officielle, non vérifiée) — [résultat de recherche, topic GitHub "perfex"](https://proxy-dev.blitzz.co/proxy/123456/github.com/topics/perfex)

### Inferences
- Perfex a environ 3,3 fois plus de ventes du produit principal (26K contre ~8K), et cela se retrouve dans la taille et la rentabilité de son marché d'extensions.
- La documentation développeur de Perfex (hooks documentés, guide des modules) paraît plus fournie que celle de RISE, qui se limite à une introduction.

### Gaps
- Nombre exact de modules Perfex ou RISE (sans doublons, sans le produit principal, sans articles hors sujet) : non disponible.
- Je n'ai pas trouvé de place de marché sur perfexcrm.com (perfexcrm.com/modules/ renvoie 404).
- Je n'ai pas relevé les dernières versions du cœur Perfex et RISE à octobre 2026.

## Modules clés pour en faire un ERP (vendeur, prix, ventes, avis, mise à jour)

### Takeaway
Perfex dispose d'une suite ERP complète et maintenue, surtout chez GreenTech Solutions : stock, achats, comptabilité, RH, paie, fabrication, ventes omnicanal et point de vente, logistique, mises à jour en juillet-août 2026. RISE a les mêmes modules GreenTech, mais avec 10 à 15 fois moins de ventes et une dernière mise à jour en septembre 2022, donc un risque réel d'abandon. Je n'ai trouvé ni fabrication ni point de vente pour RISE.

### Cited Findings
**Perfex** (relevé du 19/10/2026)
- Inventory Management (GreenTech_Solutions) : 99 $, 2K ventes, 100 avis, mis à jour le 22/07/2026 — [CodeCanyon "perfex"](https://codecanyon.net/search/perfex)
- Accounting and Bookkeeping (GreenTech) : 109 $, 1.7K ventes, 93 avis, 22/07/2026 — [idem](https://codecanyon.net/search/perfex)
- Purchase Management (GreenTech) : 99 $, 1.7K ventes, 110 avis, 22/07/2026 — [idem](https://codecanyon.net/search/perfex)
- HR Records (GreenTech) : 99 $, 949 ventes, 40 avis, 01/08/2026 — [idem](https://codecanyon.net/search/perfex)
- HR Payroll (GreenTech) : 99 $, 791 ventes, 40 avis, 22/07/2026 ; HRM & Workforce Automation (themesic) : 59 $, 643 ventes, 10 avis, 12/10/2026 — [CodeCanyon "perfex payroll"](https://codecanyon.net/search/perfex%20payroll)
- Manufacturing Management (GreenTech) : 99 $, 430 ventes, 21 avis, 23/07/2026 ; Quality Management : 79 $, 16 ventes ; Cost Management : 79 $, 2 ventes, 16/10/2026 — [CodeCanyon "perfex manufacturing"](https://codecanyon.net/search/perfex%20manufacturing)
- Omni Channel Sales (point de vente et ventes omnicanal, GreenTech) : 99 $, 554 ventes, 33 avis, 22/07/2026 ; Perfex Shop eCommerce/POS/Inventory (themesic) : 69 $, 631 ventes, 14 avis, 10/09/2026 ; Delivery Note (ulutfa) : 59 $, 99 ventes — [CodeCanyon "perfex pos"](https://codecanyon.net/search/perfex%20pos)
- WooCommerce Module (Techy4m) : 49 $, 536 ventes, 24 avis, 30/04/2026 — [CodeCanyon "perfex"](https://codecanyon.net/search/perfex)
- Autres modules GreenTech pour Perfex : Logistics Management (109 $, 71 ventes), Service Management (108 ventes), Document Management (207 ventes), Workflow Automation (99 $, 84 ventes), Report Builder (93 ventes), Rental, Real Estate, Fleet ; connecteurs QuickBooks (44 ventes), Xero, Zoho, Sage et FreshBooks (79 $ chacun). GreenTech a 62 articles sur CodeCanyon, note d'auteur 4,82 sur 879 notes — [GreenTech portfolio](https://codecanyon.net/user/greentech_solutions/portfolio)

**RISE** (relevé du 19/10/2026)
- Accounting and Bookkeeping (GreenTech) : 109 $, 146 ventes, mis à jour le 09/09/2022 — [CodeCanyon "rise crm"](https://codecanyon.net/search/rise%20crm)
- Inventory Management (GreenTech) : 99 $, 138 ventes, 15/09/2022 — [idem](https://codecanyon.net/search/rise%20crm)
- Purchase Management (GreenTech) : 99 $, 127 ventes, 18/09/2022 — [idem](https://codecanyon.net/search/rise%20crm)
- HR Records : 99 $, 111 ventes, 18/09/2022 ; HR Payroll : 99 $, 76 ventes, 18/09/2022 ; Recruitment : 64 $, 80 ventes, 19/01/2026 ; Auto Attendance : 54 $, 83 ventes, 10/07/2025 — [idem](https://codecanyon.net/search/rise%20crm)
- Assets Management (SketchCode) : 59 $, 109 ventes, 16/09/2022 ; Omni Channel Sales RISE (GreenTech) : 79 $, 3 ventes ; Fixed Equipment Management (11 ventes) ; Invoice Builder (26 ventes) ; Fleet (10 ventes) — [idem](https://codecanyon.net/search/rise%20crm) ; [GreenTech portfolio](https://codecanyon.net/user/greentech_solutions/portfolio)
- Xero Integration (by8e) : 39 $, 1 vente, 23/04/2026 — [CodeCanyon "rise crm"](https://codecanyon.net/search/rise%20crm)
- Plugins RISE les plus vendus, hors ERP : Mailbox (79 $, 456 ventes), Password Manager (SketchCode, 64 $, 229 ventes), Easy Backup (189 ventes), Login as Client (147 ventes, 2022) — [CodeCanyon "rise crm modules"](https://codecanyon.net/search/rise%20crm%20modules)

### Inferences
- Pour en faire un ERP, Perfex est nettement mieux servi : GreenTech fait évoluer sa suite Perfex en 2026, alors que ses plugins RISE stock, achats, comptabilité et RH n'ont pas été mis à jour depuis septembre 2022. Leur compatibilité avec le RISE actuel est donc à vérifier avant tout achat.
- Une suite ERP Perfex chez GreenTech (stock, achats, comptabilité, RH, paie, fabrication, ventes omnicanal) coûte environ 700 $ en licences régulières, en additionnant les prix ci-dessus.

### Gaps
- Pages 2 et 3 du portfolio GreenTech non lues, donc la liste complète des 62 articles manque.
- Notes moyennes par module non visibles dans le texte des pages de recherche.
- Aucun module de fabrication ou de point de vente RISE trouvé : absence probable, mais pas prouvée.

## SaaS multi-entreprises, API, webhooks, IA, WhatsApp, mobile

### Takeaway
Pour un SaaS intégré à l'IA, Perfex mène largement. Il a deux modules multi-entreprises maintenus (ulutfa, 1.1K ventes ; Themesic « Official », 433 ventes), une API REST avec webhooks et un serveur MCP intégré (Themesic v3.0, environ 2,9K ventes, chiffres du vendeur), au moins 17 modules d'IA et plusieurs intégrations WhatsApp Cloud API. RISE a un plugin multi-entreprises (ulutfa, 147 ventes, mis à jour le 30/09/2026), une API REST (289 ventes), un pont MCP quasi inutilisé (2 ventes) et peu de modules d'IA.

### Cited Findings
**Multi-entreprises (SaaS)**
- Perfex CRM SaaS Module (ulutfa) : 99 $, 1.1K ventes, 273 avis, mis à jour le 04/09/2026 — [CodeCanyon "perfex crm saas"](https://codecanyon.net/search/perfex%20crm%20saas)
- Perfex CRM SaaS - The Official Multi Tenancy Support (themesic) : 79 $, 433 ventes, 18 avis, 10/09/2026 ; Perfex SaaS Bundle (themesic) : 249 $, 70 ventes ; Perfect SaaS (unique_coder) : 119 $, 175 ventes, dernière mise à jour 17/11/2024, donc probablement à l'arrêt — [idem](https://codecanyon.net/search/perfex%20crm%20saas)
- RISE CRM SaaS Plugin, multi-entreprises (ulutfa) : 99 $, 147 ventes, 30/09/2026 — [CodeCanyon "rise crm"](https://codecanyon.net/search/rise%20crm)

**API REST, webhooks, MCP**
- Le module REST API de Themesic pour Perfex, en version 3.0, ajoute un serveur MCP (`POST /api/mcp`, JSON-RPC 2.0) avec 148 outils filtrés par jeton, en lecture seule par défaut. Il fonctionne avec Claude Desktop, ChatGPT, Cursor et n8n. La v3.0 ajoute aussi des webhooks (124 événements selon le dépôt du vendeur) et un endpoint batch. Prix relevé : 59 $. Le vendeur annonce 4,91/5 sur 44 avis vérifiés et 2 941 ventes. Ce sont ses propres chiffres, présentés comme tels, et je ne les ai pas revérifiés sur la fiche — [mcpservers.org, themesic/perfex-rest-api-examples](https://mcpservers.org/servers/themesic/perfex-rest-api-examples) ; [dev.to Themesic, design notes MCP](https://dev.to/themesic/mcp-server-for-crm-ai-agents-design-notes-from-shipping-one-in-php-1c7k)
- Écart non expliqué dans les sources du vendeur : 72 chemins et 139 opérations dans l'article dev.to, contre 148 outils MCP — [dev.to Themesic (automating Perfex)](https://dev.to/themesic/automating-perfex-crm-with-a-rest-api-webhooks-openapi-and-mcp-for-ai-agents-4ghe). Les deux liens dev.to répondaient 404 au moment de la lecture : contenu connu seulement par les extraits de recherche.
- Autres options MCP pour Perfex : Perfex MCP - AI Integration Bridge (flexibyte88, 69 $, 14 ventes, 13/10/2026) ; Anna – AI Copilot & MCP Integration (designingmedia, 134 $, 31 ventes, 21/09/2026) — [CodeCanyon "perfex crm ai"](https://codecanyon.net/search/perfex%20crm%20ai). Il existe aussi un serveur MCP hébergé par viaSocket (9 actions de création : leads, clients, devis, projets, contrats, propositions) — [viaSocket MCP Perfex](https://viasocket.com/mcp/perfexcrm) — et un serveur MCP tiers qui lit directement la base MySQL de Perfex (non vérifié, et contourne les droits de l'application) — [glama.ai](https://glama.ai/mcp/servers/ru0eemu36u)
- RISE : REST API Plugin, 39 $, 289 ventes (extrait de recherche, vendeur et date non relevés) — [CodeCanyon "rise crm api"](https://codecanyon.net/search/rise%20crm%20api) ; RISE MCP - AI Integration Bridge (flexibyte88) : 59 $, 2 ventes, 01/09/2026 — [CodeCanyon "rise crm ai"](https://codecanyon.net/search/rise%20crm%20ai)

**Modules d'IA**
- Perfex (17 articles d'IA sur 22 résultats) : Email Manager with AI Assistant (halilaltndg, 49 $, 198 ventes, 31/07/2026) ; PrediX (lenzcreativee, 79 $, 192 ventes, 21/02/2026) ; AiWriter (spagreen, 49 $, 166 ventes, dernière mise à jour 30/06/2024) ; PulseChat omnicanal IA (themesic, 59 $, 53 ventes) ; FexCall assistant d'appels IA (99 $, 51 ventes) ; OpenAI Agents & Workflows (lenzcreativee, 69 $, 31 ventes) ; TrackChat inbox avec agents IA (32 $, 38 ventes, 10/10/2026) — [CodeCanyon "perfex crm ai"](https://codecanyon.net/search/perfex%20crm%20ai)
- RISE : SynthAI (lenzcreativee, 79 $, 36 ventes, 16/10/2023) ; FlexSocial IA (5 ventes) ; RISE MCP (2 ventes) — [CodeCanyon "rise crm ai"](https://codecanyon.net/search/rise%20crm%20ai)

**WhatsApp, chat, mobile, intégrations**
- Perfex WhatsApp (16 résultats) : WhatsApp Cloud API Business Integration (themesic, 59 $, 437 ventes, 10/09/2026) ; WhatsApp Official Cloud API Chat & Marketing (themesic, 59 $, 430 ventes, 05/10/2026) ; WhatsBot (corbitaltech, 59 $, 402 ventes, 36 avis, 06/05/2026) — [CodeCanyon "perfex crm whatsapp"](https://codecanyon.net/search/perfex%20crm%20whatsapp)
- RISE : la page « rise crm modules » montre des plugins WhatsApp, Telegram, Google (Sheets, Docs, géolocalisation), OCR et paiement, sans détail relevé, plus Xrise Admin/Staff Mobile App (Flutter 3.x, 59 $, 27 ventes) — [CodeCanyon "rise crm modules"](https://codecanyon.net/search/rise%20crm%20modules)

### Inferences
- Pour piloter le CRM depuis un agent IA, comme on le ferait depuis Portia ou Avatawork, le module REST API de Themesic pour Perfex est aujourd'hui la seule brique éprouvée : MCP intégré, droits par jeton, webhooks, environ 2,9K ventes selon le vendeur. Côté RISE, il faudrait passer par l'API REST (289 ventes) et construire soi-même le serveur MCP, ou miser sur un pont à 2 ventes.
- Le multi-entreprises existe des deux côtés chez le même vendeur (ulutfa), mais la base installée est sept fois plus grande sur Perfex.

### Gaps
- Je n'ai trouvé de connecteur Zapier, Google Workspace ou Microsoft 365 dédié ni pour l'un ni pour l'autre (non recherché en détail).
- Aucune application mobile Perfex relevée lors de ce relevé (non recherchée spécifiquement).
- Le vendeur et la date du plugin REST API de RISE ne sont pas relevés.

## Vendeurs notables, qualité du support et risque d'abandon

### Takeaway
Quelques vendeurs prolifiques tiennent l'écosystème Perfex : GreenTech (62 articles, 4,82/5), Themesic (SaaS, API/MCP, WhatsApp, RH, boutique), i-Dev (Chat 1.8K, Appointly 1.5K), ulutfa (SaaS) et flexibyte88 (nombreux modules récents, peu vendus). Le risque d'abandon est surtout visible côté RISE : les plugins ERP de GreenTech n'ont pas été mis à jour depuis 2022. Côté Perfex, certains modules d'IA ou SaaS sont aussi restés figés depuis 2024.

### Cited Findings
- GreenTech_Solutions : 62 articles, note d'auteur 4,82 sur 879 notes ; ses modules Perfex principaux sont mis à jour en juillet-octobre 2026 — [GreenTech portfolio](https://codecanyon.net/user/greentech_solutions/portfolio) ; [CodeCanyon "perfex"](https://codecanyon.net/search/perfex)
- i-Dev : Perfex CRM Chat (69 $, 1.8K ventes, 78 avis, 20/06/2026) ; Appointly (69 $, 1.5K ventes, 71 avis) — [CodeCanyon "perfex"](https://codecanyon.net/search/perfex)
- flexibyte88 publie beaucoup en 2026 (Document Builder, Custom Objects, Deal Rooms, Perfex MCP, RISE MCP), avec de 2 à 14 ventes chacun — [CodeCanyon "perfex crm"](https://codecanyon.net/search/perfex%20crm)
- Signes d'abandon : plugins RISE de GreenTech mis à jour pour la dernière fois en septembre 2022 ; Login as Client RISE le 20/10/2022 ; Perfect SaaS pour Perfex le 17/11/2024 ; AiWriter pour Perfex le 30/06/2024 ; Multichannel 2FA de GreenTech pour Perfex le 18/04/2021 — [CodeCanyon "rise crm"](https://codecanyon.net/search/rise%20crm) ; [CodeCanyon "perfex crm saas"](https://codecanyon.net/search/perfex%20crm%20saas) ; [CodeCanyon "perfex crm whatsapp"](https://codecanyon.net/search/perfex%20crm%20whatsapp)
- Les deux éditeurs laissent au développeur du module la responsabilité de le maintenir lors des mises à jour majeures — [help.perfexcrm.com](https://help.perfexcrm.com/introduction-to-perfex-crm-modules/) ; [risedocs](https://risedocs.fairsketch.com/doc/view/48-introduction-of-rise-plugins)

### Inferences
- Avec les deux, on dépend de vendeurs tiers. Mais pour Perfex, chaque besoin clé (ERP, SaaS, API) est couvert par au moins deux vendeurs actifs, alors que pour RISE il n'y en a souvent qu'un, parfois à l'arrêt.

### Gaps
- Qualité réelle du support, par exemple les commentaires CodeCanyon et les retours sur les forums : non étudiée faute de temps.
- Compatibilité déclarée de chaque module avec la dernière version du cœur : non relevée.
