# US-174 — Décision : la version livrée est un commit précis

**Statut : valeurs périmées.** La version de référence pour le test d'intrusion est la version fusionnée (branche `fusion/v51`), à figer une fois sa CI verte. Les empreintes SHA-256 sont à régénérer sur ce commit par `scripts/release-archive.sh` ; les valeurs du commit `2e6f0e4` citées ci-dessous sont conservées pour mémoire et marquées périmées. La branche de remédiation a été fusionnée dans `main` le 15/10/2026 sans revue approuvée. Voir [FUSION-V51.md](FUSION-V51.md).

Décision attendue de l'acquéreur et du vendeur, à inscrire au contrat.
Préparée le 2026-10-01 par le développement.

## La question

Quel commit fait foi à la livraison finale : celui de l'audit, ou celui qui
contient les corrections de ce backlog ?

| Option | Commit | Conséquence |
| --- | --- | --- |
| A. Commit de l'audit | `3a25f206…`, sur le dépôt d'origine du vendeur | le contrat porte sur une version qui n'est pas dans ce dépôt, sans ses corrections de sécurité ; il faudrait obtenir le dépôt d'origine pour en recalculer l'empreinte |
| B. Commit final après corrections | le commit de `main` qui reçoit la branche `fix/audit-remediation`, étiqueté | le contrat porte sur ce qui est réellement livré et exploité ; empreintes reproductibles par le script |

Le développement ne tranche pas. L'option B est la seule dont l'empreinte
peut être recalculée par un tiers à partir de ce dépôt.

## Ce que la clause devrait contenir

Les valeurs ci-dessous sont celles du dernier commit poussé, à titre de
modèle. **Elles seront remplacées par celles du commit retenu** le jour de
la livraison, par `scripts/release-archive.sh <commit>`.

| Élément | Valeur à inscrire |
| --- | --- |
| Dépôt | `lagenceX/portia`, ou le nom du dépôt après transfert à l'acquéreur |
| Commit, SHA complet | `2e6f0e4b4e4abc3a9a85682d6cceb3ff0a8739ff` (périmé) |
| Étiquette | à poser sur ce commit, par exemple `v4.1.1-livraison` |
| Archive tar.gz | `df3849b7a34bdb971820e4dc4fd5fe2edf19e2d4074235a9abb1aedb2cf35306` (périmé) |
| Archive zip | `53018e6a996121f521a15506fa6b27ca251b6658f81e9947b922f5ea40d47976` (périmé) |
| Périmètre code cœur | `3404437698097d1f8c62aed27718d50abe693c947c488dbf22fa7bf6fb5a9b21` (périmé) |
| Méthode de calcul | `scripts/release-archive.sh` à ce même commit |
| Pièces jointes | `SHA256SUMS` complet, diff d'arborescence et note de traçabilité signée, [US-173](US-173-traceability-note.md) |

Formulation possible, à adapter par le juridique :

> La version du logiciel objet du présent contrat est celle du commit
> `<SHA complet>` du dépôt `<dépôt>`, dont les archives de livraison et
> le périmètre de code portent les empreintes SHA-256 listées en annexe.
> Toute version ultérieure fait l'objet d'un avenant citant son commit et
> ses empreintes.

## Après la décision

| Étape | Qui |
| --- | --- |
| Fusionner la branche de remédiation dans `main` après revue | acquéreur et développement |
| Poser l'étiquette sur le commit retenu | administrateur GitHub |
| Produire archives et empreintes sur ce commit, verser `SHA256SUMS` au dossier | développement |
| Recalculer le diff d'arborescence et faire signer la note de traçabilité | développement, puis vendeur |
| Inscrire la clause au contrat | juridique |

## Validation

| | Nom | Date | Signature |
| --- | --- | --- | --- |
| Option retenue : | | | |
| Commit retenu, SHA complet : | | | |
