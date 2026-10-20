# Perfex CRM vs RISE CRM: technical base, licensing, security, user sentiment (as of 19 Oct 2026)

Research run on 19 Oct 2026. About 20 web searches and fetches. Several official pages (Perfex changelog, RISE release notes, CodeCanyon review pages) returned 404 to the fetch tool, so some points rely on search snippets and are flagged as such.

## Stack: framework, PHP, database, code quality, upgrade path, obfuscation, licence check

### Takeaway
Perfex runs on its own maintained fork of CodeIgniter 3 and has no plan to move to CI4. It needs PHP 8.1 or later and has supported PHP 8.4 since v3.3.0. RISE says it is built on CodeIgniter 4 and lists PHP 8.x. On the framework alone, RISE has the more modern base. I found no evidence that either product's code is encrypted. Both ask for the Envato purchase code, but I did not establish how either licence check works (phone-home or not).

### Cited Findings
- Perfex CodeCanyon page (fetched 19 Oct 2026): framework "CodeIgniter" (no version given), PHP >= 8.1, MySQL 5.x/8.x, last update 14 March 2026, docs link to v3.4.0 — [CodeCanyon Perfex](https://codecanyon.net/item/perfex-powerful-open-source-crm/14013737)
- Perfex author, more than 2 years ago (exact date not shown, roughly 2023–2024): "Not at this time as Perfex CRM is now running an enhanced/improved and self manage fork of CodeIgniter 3." A later request for news (comment 30827441) got no reply from the author — [CodeCanyon comment thread](https://codecanyon.net/comments/30827441)
- Perfex changelog (search snippet): v3.2.0 requires PHP 8.1 minimum, and v3.3.0 made a session change "to fully support PHP 8.4" that logs users out during the update — [help.perfexcrm.com changelog](https://help.perfexcrm.com/category/changelog)
- The CVE-2026-7783 record shows Perfex 3.4.1 exists, with a service-layer file `application/services/AbstractKanban.php`. That suggests a CI3 `application/` layout with added service classes — [NVD CVE-2026-7783](https://nvd.nist.gov/vuln/detail/CVE-2026-7783)
- RISE CodeCanyon page (fetched 19 Oct 2026): "developed using the latest version of CodeIgniter 4 for the backend". It lists PHP 8.x, last update 16 October 2026, and "Plugin hooks" — [CodeCanyon RISE](https://codecanyon.net/item/ultimate-project-manager-crm-pro/15455641)
- RISE plugins can include "action hooks, filters, controllers, models, libraries, languages, views…" and can reach the base code. The plugin developer is responsible for staying compatible after major RISE changes — [RISE docs, plugins intro](https://risedocs.fairsketch.com/doc/view/48-introduction-of-rise-plugins); [Install plugins](https://risedocs.fairsketch.com/doc/view/133-install-plugins)
- RISE purchase code: taken from the CodeCanyon licence certificate — [risedocs](https://risedocs.fairsketch.com/doc/view/137)
- Third-party plugin licence locks are real in both ecosystems. The RISE REST API plugin vendor told a buyer to remove files "to avoid license lock during activation under a new instance/domain". On Trustpilot, a Perfex-ecosystem buyer complained about a payment module "that deactivates itself" — [CodeCanyon search "rise crm api"](https://codecanyon.net/search/rise%20crm%20api); [Trustpilot myperfexcrm.com](https://www.trustpilot.com/review/myperfexcrm.com)

### Inferences
- CI3 has reached end of life upstream. With Perfex, security for the framework layer depends entirely on the vendor's private fork. RISE on CI4 shares an upstream that is still maintained.
- Neither product is Symfony. Integrating either one into Portia means running it as a separate PHP app (one instance per client) behind an API, not as a library.
- Licence locks tied to a domain or instance (seen at least in third-party plugins) clash with "one instance per client, provisioned automatically". Every new instance could need its own activation.

### Gaps
- The exact CI3 fork version, whether Perfex supports PHP 8.3, and whether RISE supports 8.2/8.3/8.4 (the official changelogs were unreachable).
- Whether Perfex or RISE core phones home or checks the domain at runtime. The name "Perfex: Powerful Open Source CRM" suggests readable, unencrypted source, but I did not confirm this from a primary source.
- I found no independent code-quality review (static analysis, tests) for either product.

## Licensing: Envato Regular vs Extended for SaaS, one instance per licence, official SaaS editions

### Takeaway
Under Envato's terms, a paid SaaS where end users pay needs an Extended licence, and each licence covers one end product. Envato has no multi-client licence. The Perfex author goes further: one Extended licence per client and per installation, and the code is "not optimized to work as SaaS". Neither vendor sells an official SaaS edition. Multi-tenant SaaS modules exist only from third-party sellers.

### Cited Findings
- Envato FAQ: "If the end users need to pay to see the end product, you need an Extended License." "The Extended License only allows for a single end product." "At this time we don't have a developer or multi-client license for themes and code items." For a paid service where users customise their own output, Extended is required "because your users are charged to access your service", and "on demand" products need one licence per product made — [Envato licence FAQ](https://codecanyon.net/licenses/faq)
- Prices (19 Oct 2026). Perfex: Regular $89, Extended $385 — [CodeCanyon Perfex](https://codecanyon.net/item/perfex-powerful-open-source-crm/14013737). RISE: Regular $89, Extended $999 — [CodeCanyon RISE](https://codecanyon.net/item/ultimate-project-manager-crm-pro/15455641)
- Perfex author: "Perfex CRM code is not optimized to work as SaaS"; "you can bill 1 client per 1 extended license and installation"; "Perfex CRM only works as a single business unit at this time" (more than 2 years ago) — [CodeCanyon comments](https://codecanyon.net/comments/30827441)
- Third-party Perfex SaaS modules. "SaaS module for Perfex CRM – Multi Tenancy Support" (about $79–89, about 400 sales, one database per tenant) claims to be recommended by the Perfex team, which I did not verify. Others: "Perfect SaaS" ($119, about 173 sales) and a "Perfex CRM SaaS Module" ($100, about 1.1K sales). The Perfex sales page links a third-party SaaS module, not a core feature — [SaaS module 45902802](https://codecanyon.net/item/saas-module-for-perfex-crm-multitenancy-support/45902802); [Perfect SaaS 47254047](https://codecanyon.net/item/perfect-saas-powerful-multitenancy-module-for-perfex-crm/47254047); [CodeCanyon Perfex](https://codecanyon.net/item/perfex-powerful-open-source-crm/14013737)
- RISE: no SaaS mention on the item page. A third-party "RISE CRM SaaS Plugin" exists (CI, PHP 7.x–8.x, updated 17 Dec 2025, 144 sales). Its vendor turned down a customisation request — [CodeCanyon search "rise saas"](https://codecanyon.net/search/rise%20saas)

### Inferences
- For Portia (one instance per paying client), a strict reading means one Extended licence per client: $385 per client for Perfex, $999 per client for RISE, plus any paid plugins (API) per instance. RISE costs about 2.6 times more per client.
- A third-party SaaS module does not change the Envato licence: it is still one end product. Whether a single Extended licence covers a multi-tenant SaaS, with one product and many paying users, is open to interpretation. The Perfex author's reading (one client per licence) is the strict one, so get it in writing from the vendor.
- Neither vendor gives an authorisation for embedded or white-label resale in a third-party platform. Written agreement or a direct OEM licence would be needed.

### Gaps
- No public RISE (fairsketch) statement on SaaS or multi-tenant use was found.
- The current Perfex position (the author's quotes are more than 2 years old) needs re-confirming.

## API: native REST, auth, coverage, webhooks, programmatic custom fields

### Takeaway
Neither core product has a documented native public REST API. Both rely on paid third-party modules. Perfex's ecosystem is far more mature here: the Themesic module offers an OpenAPI spec, webhooks with 124 events signed with HMAC, custom tables, and an MCP server in v3.0. RISE has a small REST API plugin ($39, 299 sales) with reports of deactivation.

### Cited Findings
- "REST API for Perfex CRM" (Themesic). v2.1.5 adds dynamic custom-table endpoints, Zapier/Make/n8n, and HMAC-signed event webhooks. v3.0 adds "an MCP server for AI agents", webhooks with 124 events and retries, and batch operations (capped at 50 per request). Tokens live under Setup > API > API Management, and an OpenAPI spec is at /api/openapi. All of this is vendor-published — [CodeCanyon REST API for Perfex](https://codecanyon.net/item/rest-api-for-perfex-crm/25278359); [dev.to Themesic](https://dev.to/themesic/automating-perfex-crm-with-a-rest-api-webhooks-openapi-and-mcp-for-ai-agents-4ghe); [mcpservers.org](https://mcpservers.org/servers/themesic/perfex-rest-api-examples)
- A separate Perfex Webhooks module (create/update/delete events) states "Custom fields are supported" — [Webhooks module 38350010](https://codecanyon.net/item/webhooks-module-for-perfex-crm/38350010)
- RISE item page: no public API described. Integrations listed: Pusher, Google Calendar, GitHub, Bitbucket, plugin hooks — [CodeCanyon RISE](https://codecanyon.net/item/ultimate-project-manager-crm-pro/15455641)
- "REST API Plugin for RISE CRM" (third party, $39, 299 sales, updated 15 Apr 2026). One buyer: "API keeps getting deactivated every 5 days". Another reported licence-activation problems — [CodeCanyon search "rise crm api"](https://codecanyon.net/search/rise%20crm%20api)
- An open-source n8n community node exists for the RISE REST API — [neura.market](https://neura.market/ai-tools-directory/ai-agents/n8n-nodes-risecrm-restapi)

### Inferences
- For configuration by AI agents through MCP, Perfex plus Themesic already provides an MCP server and OpenAPI. The vendor's claims still need testing. With RISE, the API layer would have to be largely built in-house, as a plugin or CI4 controllers.
- Creating custom fields through the API is not clearly documented for either. On Perfex, "custom tables" and webhooks that carry custom fields are promising leads. A spike is needed.

### Gaps
- No auth details (scopes, per-user tokens) or coverage map for either API.
- No primary evidence of custom-field creation endpoints for either.

## Security: known CVEs and vendor response

### Takeaway
Both have a steady stream of medium-severity flaws (stored XSS/HTML injection, access control, SQL injection). Perfex shows a traceable fix pattern: CVE-2025-10341..10346 were fixed in 3.4.0. For CVE-2026-7783, a SQL injection in ≤3.4.1 with a public exploit, I found no confirmed fix version. RISE has several 2025 CVEs on v3.9.4 with "no vendor patch" reported by aggregators, plus an older SQL injection (3.7.0) with a public exploit.

### Cited Findings
- Perfex. CVE-2025-10341 to -10346: six stored XSS/HTML injection flaws in v3.2.1 (expenses, subscriptions, knowledge base…), CVSS 4.0 at 5.1. INCIBE-CERT notice of 29 Sep 2025; fixed in 3.4.0 — [INCIBE-CERT](https://www.incibe.es/index.php/en/incibe-cert/notices/aviso/multiple-vulnerabilities-perfex-crm); [SentinelOne CVE-2025-10343](https://www.sentinelone.com/vulnerability-database/cve-2025-10343/)
- Perfex. CVE-2026-7783 (published 4–5 May 2026): SQL injection in `AbstractKanban::applySortQuery` (Kanban admin), versions up to 3.4.1, remote, public exploit, CVSS 3.1 at 6.3. No fixed version confirmed. Credited to Jobyer Ahmed (Bytium) — [NVD](https://nvd.nist.gov/vuln/detail/CVE-2026-7783); [Tenable](https://www.tenable.com/cve/CVE-2026-7783)
- Perfex. CVE-2026-7782 (May 2026, authorisation flaw on projects), from an aggregator only. Also CVE-2025-3219. One aggregator counts 13 CVEs for the vendor in total — [cvelogic perfexcrm](https://www.cvelogic.com/vendor/perfexcrm); [SOCRadar CVE-2025-3219](https://socradar.io/free-tools/cve-radar/CVE-2025-3219)
- RISE. CVE-2025-41101: HTML injection in v3.8.1 (projects/save), INCIBE, fixed in 3.9 — [OpenCVE](https://app.opencve.io/cve/CVE-2025-41101)
- RISE. CVE-2025-56807: XSS through the file explorer (admin) in 3.9.4, public exploit, "no vendor patch" per vuln.today — [NVD](https://nvd.nist.gov/vuln/detail/cve-2025-56807); [vuln.today](https://vuln.today/cve/CVE-2025-56807)
- RISE. CVE-2025-63293: insecure permissions in 3.9.4. An authenticated user can comment on or attach files to tickets they are not allowed to see — [NVD](https://nvd.nist.gov/vuln/detail/CVE-2025-63293)
- RISE. CVE-2025-60378: stored HTML injection in invoices and messages (Feedly CVSS 8.1), versions and fix not specified — [PT dbugs](https://dbugs.ptsecurity.com/researchers/Ajansha)
- RISE. CVE-2024-8945: SQL injection in 3.7.0 (/dashboard/save), public exploit. Older: CVE-2019-18884 (CSRF, 2.3) — [GCVE](https://db.gcve.eu/vuln/cve-2024-8945)
- CVE-2020-37004 concerns "Ultimate Project Manager CRM PRO" 2.0.5, a different product line. Do not attribute it to RISE — [OpenCVE](https://opencve.alliance.unm.edu/cve/CVE-2020-37004)

### Inferences
- The broken-access-control flaws (RISE CVE-2025-63293, Perfex CVE-2026-7782) are the worst news for Portia. AI agents acting with a user's rights would inherit these permission gaps.
- Neither vendor publishes a security policy or security advisories I could find. Fix times can only be estimated from version jumps.
- Either one needs a WAF or isolation, prompt patching, and an independent pentest before production. That matches the Infosoluces pentest already planned for Portia.

### Gaps
- No primary vendor advisory for any of these CVEs. No confirmed fix version for CVE-2026-7783 or CVE-2025-56807/63293/60378.
- Exploit-DB and WPScan-style sources were not checked directly (search budget).

## User sentiment: ratings, sales, comments, reviews, support

### Takeaway
Both are rated very highly on CodeCanyon (about 4.9). Perfex has about 3.3 times the sales and a much larger third-party ecosystem. Independent sentiment (G2, Capterra, Reddit) is almost nonexistent for both. The negatives that do appear mostly concern third-party modules (licence locks, deactivations) rather than the core.

### Cited Findings
- Perfex: 4.88/5 from about 1.5K ratings, 25,981 sales, about 10.8K comments (19 Oct 2026) — [CodeCanyon Perfex](https://codecanyon.net/item/perfex-powerful-open-source-crm/14013737)
- RISE: 4.89/5 from 553 ratings, 7,984 sales, author FairSketch (Elite Author), updated 16 Oct 2026 — [CodeCanyon RISE](https://codecanyon.net/item/ultimate-project-manager-crm-pro/15455641)
- Perfex anecdote: activated "in less than 5 minutes" (a single review) — [CodeCanyon search](https://codecanyon.net/comments/30559441)
- Trustpilot "myperfexcrm.com" (a third-party service provider, not the publisher): 1-star reviews about a module that deactivates itself and poor communication, nothing in the last 12 months — [Trustpilot](https://www.trustpilot.com/review/myperfexcrm.com)
- A competitor blog claims Perfex trails on integrations and advanced communication. The source is biased — [Drop Cowboy](https://dropcowboy.com/blog/is-perfex-crm-right-for-your-business)
- The RISE Capterra listing found (ID 1217577) is filed under "Real Estate CRM" and may be a different product — [Capterra ZA](https://www.capterra.co.za/software/1217577/RISE)
- FairSketch does not support third-party plugins: "Third-party plugins are not developed or maintained by fairsketch" — [risedocs install plugins](https://risedocs.fairsketch.com/doc/view/133-install-plugins)

### Inferences
- A larger installed base and ecosystem (Perfex) means more ready-made modules (SaaS, API, MCP), but also more third-party code of uneven quality to audit.
- RISE is more integrated and more modern technically, but thin on API and SaaS. More work to build in-house.

### Gaps
- The CodeCanyon review pages could not be fetched (404), so I have no distribution of recent complaints. No usable Reddit, G2 or Capterra reviews found for either.

## French / OHADA localisation, French invoice compliance, Factur-X

### Takeaway
No result showed native Factur-X or e-invoicing (France 2026 reform) support in either Perfex or RISE. Both need a custom development or an external e-invoicing platform (PA/PDP) for France. I found nothing on OHADA.

### Cited Findings
- Searching "Perfex CRM Factur-X / facture électronique" only returned Odoo modules (OCA Factur-X with SIRET in the XML) — [OCA Factur-X](https://odoo-community.org/shop/factur-x-invoices-for-france-5224)
- Context: Factur-X = PDF/A-3 plus CII XML, AFNOR Z 111-200 standard. Reform starts September 2026 (receiving e-invoices; issuing for large companies and mid-size enterprises) — [Lido](https://www.lido.app/fr/factur-x)

### Inferences
- If Portia has to issue French invoices from the CRM, neither product is compliant out of the box. Better to keep invoicing in a specialised tool or plan a Factur-X generator plus a PA connection.

### Gaps
- I could not confirm that French language files ship with each core product, or how complete they are. Perfex is widely known to ship a "french" language folder, but this was not verified for 2026.
- No information on OHADA (SYSCOHADA) compliance or the XOF currency for either.
