# Perfex CRM vs RISE CRM — native (core) feature inventory, October 2026

Research date: 19 October 2026. Sources: CodeCanyon item pages, official changelogs (help.perfexcrm.com, risedocs.fairsketch.com), CodeCanyon search listings for add-ons. Items marked "(unverified)" come from general knowledge, not from a page read during this research.

## 1. Current version, last update, release cadence

### Takeaway
RISE is at **4.1 (15 Oct 2026)** with a very steady cadence (about 14 releases in 2 years, two majors in 2026: 4.0 adding AI, 4.1). Perfex is at **3.4.1 (13 Mar 2026)**, about 5 to 7 releases in 2 years, with a ~7-month gap since the last release (a critical security fix).

### Cited Findings
- Perfex CodeCanyon page: last update 14 March 2026, 25,981 sales, 4.88/5 from 1.5K reviews, needs PHP 8.1+ — [CodeCanyon Perfex](https://codecanyon.net/item/perfex-powerful-open-source-crm/14013737)
- Perfex 3.4.1, 13 Mar 2026: fixes a **critical unauthenticated remote code execution** (insecure deserialization in a bundled third-party library) that affects most earlier releases ("All installations should update immediately"). Also: lead turns into a customer when a proposal is accepted, proposal-to-invoice automation, PHP 8.5 support, new hooks (PDF library, SQL joins in admin tables), clearing the email queue, client status changes limited to authorized staff — [Perfex 3.4.1](https://help.perfexcrm.com/version-3-4-1/)
- Perfex 3.4.0, 8 Sep 2025: e-invoicing (JSON/XML templates, bulk export of invoices and credit notes), optional line items on estimates and proposals, multiple personal project notes, unused languages can be switched off, invoice sent automatically when an accepted estimate is invoiced, French number-to-words for other currencies — [Perfex 3.4.0](https://help.perfexcrm.com/version-3-4-0/)
- Perfex 3.3.0, 22 Apr 2025: **OpenAI module** (ticket summaries, suggested ticket replies, fine-tuning on the knowledge base and predefined replies, tone settings), Stripe API "Basil", new `get_country` hook — [Perfex 3.3.0](https://help.perfexcrm.com/version-3-3-0/)
- Perfex 3.2.0, 5 Nov 2024: new UI, redesigned ticket, contract and expense views, Stripe iDEAL gateway, public ticket form can be switched off, PHP 8.4, minimum PHP 8.1 — [Perfex 3.2.0](https://help.perfexcrm.com/version-3-2-0/)
- Perfex version order: 3.1.2 → 3.1.3-3.1.4 → 3.1.5 → 3.1.6 → 3.2.0 → 3.2.1 → 3.3.0 → 3.3.1 → 3.4.0 → 3.4.1 — [Perfex changelog index](https://help.perfexcrm.com/category/changelog)
- RISE CodeCanyon page: last update 16 Oct 2026, 7,984 sales, 4.89/5 from 553 reviews, CodeIgniter 4 + Bootstrap 5, PHP 8.x / MySQL 8.x — [CodeCanyon RISE](https://codecanyon.net/item/rise-ultimate-project-manager/15455641)
- RISE releases: 3.6 (28 Feb 2024), 3.6.1 (13 Mar 2024), 3.7 (31 Aug 2024), 3.7.1 (9 Sep 2024), 3.8 (1 Jan 2025), 3.8.1 (3 Jan 2025), 3.8.2 (21 Jan 2025), 3.9 (6 May 2025), 3.9.1 (17 May 2025), 3.9.2 (20 Jun 2025), 3.9.3 (26 Jun 2025), 3.9.4 (19 Jul 2025), 3.9.5 (29 Nov 2025), 3.9.6 (11 Dec 2025), 4.0 (22 Jul 2026), 4.1 (15 Oct 2026). Releases go back to 1.0 (28 Mar 2016) — [RISE change logs](https://risedocs.fairsketch.com/knowledge_base/category/4)
- RISE 4.0 (22 Jul 2026): AI Assistant (ChatGPT and Gemini), custom AI agents, AI chatbox, quick-assist menu, AI-drafted ticket replies; time tracking on general tasks and tickets; sales rep field on invoices; payment before order in the store; knowledge base for logged-in clients only; widget for contracts nearing expiry; item images in proposals and contracts; CodeIgniter 4.7.3; fix for a Stripe subscription webhook bug and some XSS — [RISE 4.0](https://risedocs.fairsketch.com/knowledge_base/view/181-version-4-0-22-july-2026)
- RISE 4.1 (15 Oct 2026): new minimal UI theme, better external tickets view, redesigned email templates, CodeIgniter 4.7.5, **security fixes (upgrade recommended)**, fix for pages breaking when there are many custom fields — [RISE 4.1](https://risedocs.fairsketch.com/knowledge_base/view/182-version-4-1-15-october-2026)

### Inferences
- In the last 24 months (Oct 2024 to Oct 2026), RISE shipped about 13 releases (3.7.1 to 4.1) and Perfex about 5 dated ones (3.2.0, 3.3.0, 3.4.0, 3.4.1, plus 3.2.1/3.3.1 undated). RISE is maintained more actively. Perfex has more than 3× the sales and a much larger add-on ecosystem.
- Both products had security releases in 2026 (Perfex 3.4.1 with an RCE; RISE 4.1 with unnamed "security issues"). Staying up to date is mandatory with either.

### Gaps
- Exact dates of Perfex 3.2.1 and 3.3.1 were not retrieved.
- The CodeCanyon Perfex page does not show the version number; 3.4.1 is inferred from the changelog plus the 13/14 March date match.

## 2. Core modules side by side (out of the box)

### Takeaway
Both cover the CRM + billing + projects + support core. **Perfex** is stronger on the sales/finance side (leads with email import and web-to-lead forms, proposals, credit notes, subscriptions, contracts, goals, surveys, more built-in gateways, e-invoicing). **RISE** is broader on team and operations (native attendance and leave, team and client chat, wiki, notes, online store/orders, GitHub/Bitbucket commit tracking, Google Calendar sync, Slack, AI agents).

### Cited Findings
Perfex (core) — [CodeCanyon Perfex](https://codecanyon.net/item/perfex-powerful-open-source-crm/14013737) unless noted:
- Leads: kanban stages (drag and drop), notes, proposals, CSV import, auto-import from email, unlimited web-to-lead forms.
- Customers/contacts with per-contact permissions; client portal with financial data.
- Proposals (accept/decline, thank-you and overdue emails); estimates that turn into invoices automatically; optional items (3.4.0).
- Invoices: per-item tax, multiple currencies, recurring invoices; credit notes (e-invoice export of invoices and credit notes in 3.4.0 — [3.4.0](https://help.perfexcrm.com/version-3-4-0/)).
- Payment gateways built in: PayPal, Stripe, Mollie, Authorize.net, 2Checkout, PayU Money, Braintree (+ Stripe iDEAL since 3.2.0 — [3.2.0](https://help.perfexcrm.com/version-3-2-0/)).
- Expenses, recurring and billable to clients. Subscriptions (Stripe) (the "subscription plan dropdown" fix confirms the module — [3.4.0](https://help.perfexcrm.com/version-3-4-0/)).
- Contracts with start/end dates, PDF, expiry reminders.
- Projects: time tracking per staff member, expenses, invoices, **Gantt**, milestones with drag-and-drop tasks.
- Tasks: multiple assignees, followers, comments, attachments, recurring tasks, links to other records.
- Tickets: auto-responses, private notes, assignment, canned replies, priorities and statuses, import by email (pipe or IMAP) per department; departments.
- Knowledge base with "helpful" votes.
- Staff: roles and permissions with per-person overrides; reminders; goals; to-do lists; events (private/public) and a per-staff calendar; newsfeed; media library; activity log; surveys.
- Reports: sales, expenses, customers, lead conversion.
- Email templates with merge fields, multilingual; custom fields (customers, leads, tickets, invoices, estimates, company...); menu that can be reorganized; custom CSS; automatic database backups; encryption of sensitive data; reCAPTCHA.
- AI: OpenAI module since 3.3.0 (tickets + knowledge base) — [3.3.0](https://help.perfexcrm.com/version-3-3-0/)
- **Not built in, sold separately (third-party)**: employee chat, appointments, REST API, SaaS multi-tenancy, SMS, email builder — [CodeCanyon Perfex](https://codecanyon.net/item/perfex-powerful-open-source-crm/14013737)

RISE (core) — [CodeCanyon RISE](https://codecanyon.net/item/rise-ultimate-project-manager/15455641) unless noted:
- Leads with kanban; proposals; estimate request forms (public).
- Clients, client portal, file sharing with folders.
- Invoices, **e-invoices**, credit notes; payments PayPal, Stripe, Paytm, cash; recurring subscriptions; recurring invoices and expenses.
- Expenses with **profit and loss report**.
- **Online store** of products/services + order management (+ payment before order in 4.0 — [4.0](https://risedocs.fairsketch.com/knowledge_base/view/181-version-4-0-22-july-2026)).
- Contracts (+ expiry widget in 4.0).
- Projects/tasks: assignees, collaborators, kanban, milestones, checklists, automatic progress, pinned comments, change logs, GitHub/Bitbucket commits; time tracking per task (+ general tasks and tickets in 4.0). **Gantt: not listed** on the page (see Gaps).
- Tickets created from email, labels, predefined replies, assignment; knowledge base; internal wiki.
- Team and client **chat** (with permissions, Pusher optional); announcements; timeline posts.
- **Attendance and leave** native; role-based permissions; file manager with per-folder permissions.
- Recurring tasks and events; **Google Calendar sync**; notifications by email, on screen, Slack, mobile.
- Reminders, sticky notes, personal notes, calendar, private to-do list.
- Customization: themes, drag-and-drop menu, custom fields, languages, email templates, custom pages, feature toggles, **plugin hooks**; one-click update.
- AI: several AI agents, can be trained on your own data (chat, summaries, writing, ticket replies, notes/to-dos generation); ChatGPT + Gemini (4.0).

### Inferences
- Built-in HR (attendance/leave) and chat: **RISE yes, Perfex no** (chat is a paid add-on for Perfex).
- Proposals + leads + web forms + surveys + goals: **Perfex deeper** (email import of leads, web-to-lead forms, surveys, goals are not listed by RISE).
- Built-in payment gateways: **Perfex 8** vs **RISE 3 + cash** (based on the item pages).

### Gaps
- RISE Gantt: not mentioned on the item page read; RISE has historically had a Gantt view on projects (unverified, to be checked on the demo).
- RISE multi-currency and taxes: not mentioned on the item page; RISE has had per-client currency and invoice taxes for a long time (unverified).
- Native REST API in RISE: no mention; no third-party API plugin seen on page 1 of the CodeCanyon search; a Webhooks plugin exists (themesic, $59) — [CodeCanyon RISE plugins](https://codecanyon.net/search/rise%20crm%20plugin)
- French language: Perfex mentions multilingual email templates and the French number-to-words generator ([3.4.0](https://help.perfexcrm.com/version-3-4-0/)), which points to French being supported; RISE lists "languages". The presence of a complete French translation shipped in the package was not confirmed for either (unverified; both have historically included a French file).
- Official mobile apps: none native for either. RISE mentions "mobile alerts" without an app. For Perfex, the mobile apps are third-party (Flutex $49, Glofex $49/$45, DiveshFlow $99) — [CodeCanyon Perfex API search](https://codecanyon.net/search/perfex%20rest%20api)

## 3. What is missing natively (inventory, purchasing, accounting, payroll, manufacturing)

### Takeaway
**Neither has** inventory, purchasing, general accounting, payroll or manufacturing in the core. For both, these gaps are filled by the **same vendor, GreenTech_Solutions** (Perfex modules / RISE plugins at about the same prices). The Perfex ecosystem is ~10× bigger in sales.

### Cited Findings
- Perfex (GreenTech): Accounting & Bookkeeping $109 (1.7K sales), HR Payroll $99 (791), HR Records $99 (949), Inventory $99 (2K), Purchase $99 (1.7K), Manufacturing $99 (430); Webhooks (themesic) $59 (635); Zapier $59 (176); 393 results for "perfex module" — [CodeCanyon Perfex modules](https://codecanyon.net/search/perfex%20module)
- Perfex REST API (themesic) $79, 3K sales; GraphQL $49; Customers REST API $59 — [CodeCanyon Perfex REST API](https://codecanyon.net/search/perfex%20rest%20api)
- RISE (GreenTech): Inventory $99 (138), Accounting $109 (146), Purchase $99 (127), HR Records $99 (111), HR Payroll $99 (76), Recruitment $79, Manufacturing $99 (12), Fleet $89; SaaS plugin (ulutfa) $99 (147); Webhooks (themesic) $59 (174); Mailbox $79; Custom Objects $59; 103 results — [CodeCanyon RISE plugins](https://codecanyon.net/search/rise%20crm%20plugin)

### Inferences
- For a light ERP, the full stack (accounting + inventory + purchasing + payroll) costs about $400-$410 in add-ons on either side, on top of the core licence; maintenance depends on a third-party vendor.
- The very large sales gap (e.g. Inventory 2K vs 138) means much more field testing and compatibility tracking on the Perfex side.

### Gaps
- Add-on prices are CodeCanyon list prices (regular licence) on the day of the search; their extended licences were not read.

## 4. Permissions, client portal, customization

### Takeaway
Perfex: roles + **per-staff overrides**, per-contact permissions in the portal, hooks + overridable language strings. RISE: roles, permissions on chat and file manager folders, feature toggles, custom pages, a documented plugin system (hooks, functions).

### Cited Findings
- Perfex: "Roles and permissions, with overrides per staff member"; contacts with permissions; action hooks and overridable language strings to avoid editing the core — [CodeCanyon Perfex](https://codecanyon.net/item/perfex-powerful-open-source-crm/14013737); new hooks in 3.3.0 and 3.4.1 — [3.4.1](https://help.perfexcrm.com/version-3-4-1/)
- Perfex 3.4.1 limits client status changes to authorized staff — [3.4.1](https://help.perfexcrm.com/version-3-4-1/)
- RISE: role-based permissions, chat with permission controls, file manager with per-folder permissions, feature toggles, plugin hooks — [CodeCanyon RISE](https://codecanyon.net/item/rise-ultimate-project-manager/15455641); plugin docs (introduction, first plugin, functions, hooks, best practices) — [RISE Plugins docs](https://risedocs.fairsketch.com/knowledge_base/category/5)
- RISE client portal: knowledge base for logged-in clients only (4.0), gender field can be switched off (4.1) — [4.0](https://risedocs.fairsketch.com/knowledge_base/view/181-version-4-0-22-july-2026), [4.1](https://risedocs.fairsketch.com/knowledge_base/view/182-version-4-1-15-october-2026)

### Gaps
- The detailed permission grid (view own / view all / create / edit / delete per module) was not read in either doc; to be checked on the demos.

## 5. Price and licences (SaaS / multi-tenant)

### Takeaway
Regular licence **$89** for both. Extended: **Perfex $385**, **RISE $999**. Neither item page explicitly allows multi-tenant SaaS; in both cases SaaS goes through a third-party module/plugin.

### Cited Findings
- Perfex: Regular $89, Extended $385; 6 months of support, extension to 12 months $31.50 — [CodeCanyon Perfex](https://codecanyon.net/item/perfex-powerful-open-source-crm/14013737)
- RISE: Regular $89, Extended $999; same support terms — [CodeCanyon RISE](https://codecanyon.net/item/rise-ultimate-project-manager/15455641)
- Envato wording (both pages): Regular = "single end product" for which end users are not charged; Extended = single end product for which end users can be charged — same sources.
- SaaS multi-tenancy: third-party module listed on the Perfex page; RISE CRM SaaS Plugin by ulutfa $99 — [CodeCanyon Perfex](https://codecanyon.net/item/perfex-powerful-open-source-crm/14013737), [CodeCanyon RISE plugins](https://codecanyon.net/search/rise%20crm%20plugin)

### Inferences
- Paid SaaS for several clients would need, at a minimum, the Extended licence (one "single end product"); whether a multi-tenant SaaS counts as a single end product under Envato's terms is unclear and should be confirmed with Envato and each author.

### Gaps
- The Perfex "Support" tab (notes on usage) and Envato's licence FAQ were not read; the authors' SaaS position is not confirmed.

## Overall summary (to settle "most complete as a CRM / light ERP")
- **Sales/finance CRM**: Perfex has the edge (lead acquisition, surveys, goals, gateways, more mature subscriptions, mature e-invoicing).
- **Collaboration/operations**: RISE has the edge (native HR, chat, wiki, store/orders, P&L, calendar sync, Slack, more advanced AI in 4.0).
- **Light ERP**: no difference in the core (nothing native on either side); same GreenTech add-ons; Perfex ecosystem far larger (393 vs 103 listings, REST API with 3K sales vs none seen for RISE).
- **Maintenance**: RISE updated more often (4.1 four days ago); Perfex had no release between March and October 2026.
