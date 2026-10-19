# ADR 001 — Frontières de l'intégration

Date : 2026-09-08. Statut : proposé, sauf choix App Server/API déjà exprimé par le propriétaire. Responsable : Architecture à désigner. Conditions de réexamen : U01/U03, changement de protocole, modèle, offre ou infrastructure.

## Contexte

Avatawork dispose de ses domaines métier, droits et crédits. Les états de génération existants sont liés au streaming web (L04/L05), les réservations ont leur propre expiration (L07). App Server apporte un protocole agentique mais ne fournit pas automatiquement une frontière SaaS ni une garantie production (E01).

## Choix proposés

1. Nouveau domaine AgentWork, API métier propre ; séparation entre tâche métier, tentative d'exécution et règlement.
2. Runner TypeScript séparé ; stdio privé ; allowlist de protocole ; aucun RPC brut public.
3. Allocation et credentials isolés par tâche, contrôle d'accès à chaque outil, contexte non fiable séparé des instructions.
4. Temporal orchestre le cycle métier ; l'outbox/lease/journal évitent les redémarrages aveugles.
5. Un seul ledger financier Avatawork ; coût fournisseur distinct du plafond facturé ; inconnu conservé comme inconnu.
6. MCP vers des outils métier contrôlés ; aucune dépendance aux API d'installation de plugins déconseillées en production.
7. Questions et approbations métier persistantes ; états RPC éphémères distincts ; mutations externes exécutées par backend après validation.
8. Pas de migration massive de l'existant, pas de deuxième orchestration pour Watch, pas de moteur alternatif développé préventivement.

## Options écartées pour cette conception

- Processus Codex partagé entre tous les clients : confusion de contexte/credentials et surface de fuite.
- Appel Codex long depuis contrôleur PHP : couplage à la connexion utilisateur et capacité FPM.
- Frontend lié directement au protocole : exposition de fonctions hors périmètre et dette de version.
- Retry automatique intégral d'une activité agentique : risque de doubles appels et effets inconnus.
- Copier une interface Desktop : capacités non garanties sur API-only et mauvais partage des responsabilités.

## Conséquences

Plusieurs composants à exploiter et qualifier, mais frontières testables. La dette ne disparaît pas : Avatawork possède l'adaptateur, les outils, le ledger et la fiabilité opérationnelle. L'absence de preuve fournisseur maintient HOLD production ; stdio n'est pas présenté comme une exception garantie.

## Validation

V01–V17 et résolution des inconnues. Aucun signataire fictif : propriétaire technique, sécurité, finance, données et relecteur indépendant à désigner. Cet ADR peut être accepté partiellement pour les composants réversibles sans valider la mise en production du moteur.
