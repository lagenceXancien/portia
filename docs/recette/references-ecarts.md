# Écarts du tableau des références (#230)

Liste des écarts entre le tableau produit par `scripts/references-table.js` et ce que fal.ai accepte. Chaque écart a un suivi ou une raison écrite.

## Modèles retirés du catalogue

| Modèle | Clé fal.ai | Date de retrait | Suite donnée |
|---|---|---|---|
| Pika 2.2 (dont « Pikascenes », départ à partir de plusieurs photos) | `fal-ai/pika/v2.2` | 29/10/2026 (annoncé par fal.ai ; les pages du modèle répondent 404 le 17/11/2026) | Retiré, plus d'écart à traiter : le travail prévu dans #232 pour Pikascenes n'a plus lieu d'être. Remplacement par MiniMax H3 Max : décision produit séparée. |
| Veo 3.1 Lite | `fal-ai/veo3.1/lite` | Annonce de retrait au 17/11/2026 sur la page fal.ai, non suivie d'effet : le 26/11/2026 la page est publique, « deprecated: false », « removed: false » | Gardé (#238). |

Ces deux modèles ne figurent plus dans le tableau (il part de `config/registry/base.json`). Les vidéos déjà générées restent dans la bibliothèque ; un « Remix » affiche le message habituel « modèle plus disponible ».

## Écart connexe, hors #238

Veo 3.1 Fast : fal.ai retire aussi son mode multi-images le 17/11/2026. Suivi : ticket R-A4 (Recette 09/11), pas traité ici.
