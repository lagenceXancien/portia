# US-002 — Purge de l'historique Git

Date d'exécution : 2026-09-25. Validation du force-push : aucune trace d'approbation dans le dépôt.
Proposition — décision de régularisation attendue (approbateur à désigner).

## Périmètre

Fichiers retirés de **tous** les commits, sur les 9 branches du dépôt
`lagenceX/portia` (outil : `git filter-repo --invert-paths`) :

| Fichier | Raison |
| --- | --- |
| `empreinte_output/avatawork_local_20260826_192928.tar.gz` | archive contenant `./.env` |
| `empreinte_output/avatawork_local_20260826_192928.zip` | archive contenant `./.env` |
| `empreinte_output/avatawork_local_20260826.tar.gz` | archive contenant `./.env` |
| `cookies.txt` | jeton JWT de session |
| `resultat_audit_tools.md` | clés d'API et clé privée citées en clair |
| `audit-results/` (9 fichiers) | rapports d'audit citant des clés en clair |

Le fichier `empreinte_output/EMPREINTE_REFERENCE.md` (empreintes seules) est conservé.

## Copies conservées hors dépôt

Les 14 fichiers ont été extraits de l'historique avant la purge et déposés
dans un stockage privé, hors Git, avec leurs empreintes SHA-256 :

| Fichier | SHA-256 |
| --- | --- |
| `audit-results/diff_arbo_20260826.txt` | `8bc24c87eba571b300a1e0a0c34bdd5ce4a47a59dab4744c85ead064dbeb8b48` |
| `audit-results/empreinte_reference_v2.sh` | `ab15bbf165ba50b320f6cb9f9901329d5273af4730c75b1444e280c6a5aec1eb` |
| `audit-results/gitleaks_arbo_20260722.json` | `b2e4e03a241916b0c6fc39f23c4e0cdcfc376c0aae4cb4338a7f60de552583c0` |
| `audit-results/gitleaks_hist_20260723.json` | `8a259f706bdf417d882fd8dc14b115bf28af8780763003084f0ca6031711922e` |
| `audit-results/grype_20260725.json` | `11208cfc93c4b5c7b219037bfdbebea14e87355ab4ac14e619b72a6ab3a4fe94` |
| `audit-results/license-checker_20260722.txt` | `4e229c22fe90d9dba9de0a25bf1a4f5da287b6a2559b906d5cdbef26697ae861` |
| `audit-results/scancode_20260723.json` | `8d1c439c12347b6eeab891a6ea3aa2e0c514088ddfdaab010638580e46282739` |
| `audit-results/semgrep_20260724.json` | `4627de72d12d1dea3c5b7d10e5b4201a77b7a20a4c0f40793e926241ea6e2b97` |
| `audit-results/trivy_20260725.json` | `87e3abb22642726a4fcee2114b759ced2b1861e83af60da096f122aeb9d6fdd4` |
| `cookies.txt` | `f163bbddbc67fa13fc4ed3103c39913be51cc73d652656f2114b8114036f5de9` |
| `empreinte_output/avatawork_local_20260826_192928.tar.gz` | `1550a93a14e83504904d53cf76ee8e84085accc442d1e4f4ef251bdf7277f344` |
| `empreinte_output/avatawork_local_20260826_192928.zip` | `f3118311fa4b33428d14dd6a82586de938acd23df4518527585f5527d7e61b59` |
| `empreinte_output/avatawork_local_20260826.tar.gz` | `c8e1c2e5e8301f1c6adb3b765895a26b785e304d92ae84a9cae421ad10685ddc` |
| `resultat_audit_tools.md` | `7f0e8992f0caa17335333fd99c063dccb73db091af2cd9ffea0942b960caba4d` |

## Vérifications

- Arbre de `main` et de `fix/audit-remediation` après réécriture : identiques
  aux originaux, aux fichiers purgés près (`git ls-tree -r` comparés).
- Nombre de commits et messages conservés (10 sur `main`, 16 sur la branche).
- `gitleaks git --log-opts=--all` sur le dépôt réécrit, avec la configuration
  `.gitleaks.toml` de la branche : **0 fuite sur 23 commits**.
- Taille du dépôt : 52 Mo avant, 8,6 Mo après.

## Correspondance des commits

| Ancien | Nouveau | Sujet |
| --- | --- | --- |
| `e62d443` | `afe753f` | Premier commit |
| `83fdba5` | `adf5aec` | Premier commit |
| `4da3860` | `ad56e83` | Premier commit |
| `45796e6` | `d384810` | update supervisord.conf |
| `e9d203c` | `e4317b5` | update entrypoint.sh |
| `d3b1156` | `26bf2a7` | reset supervisord.conf |
| `0e3f38b` | `7e53b35` | fix: normalize BYOK provider class name |
| `af5b7fe` | `5dec5d8` | retiré || true de entrypoint.sh |
| `f5fbfd4` | `ad871f0` | feat(docker): add phpMyAdmin, configurable default admin and |
| `d0de765` | `2e35248` | fix(env): prioritize getenv() over .env file to allow Docker |
| `dcdb33b` | `1cfa74e` | fix(admin): secure initial admin provisioning at startup (US |
| `ce82683` | `918953d` | fix(security): restore env precedence and cookie Secure poli |
| `72ba589` | `628a4f7` | chore(deps): fix all Composer and npm security advisories (U |
| `6cbaeda` | `0637c05` | chore(ci): allowlist admin provisioning test fixture in gitl |
| `3a85e0e` | `dddb2fd` | feat(docker): make "docker compose up -d --build" a reproduc |
| `dab139d` | `fb12cae` | chore: remove empty DocView.php request handler |

## Suites obligatoires

1. Tous les clones existants sont invalides : chaque personne doit supprimer
   son clone et recloner (les anciens commits ne se rebasent pas).
2. GitHub peut garder les anciens objets accessibles par SHA (cache, refs de
   pull request) pendant un temps : l'acquéreur peut demander leur suppression
   au support GitHub. Cela ne remplace pas la rotation.
3. Les secrets présents dans le `.env` purgé doivent être considérés comme
   compromis : rotation complète prévue par **US-003**.
