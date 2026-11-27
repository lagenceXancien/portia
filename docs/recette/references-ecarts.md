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

## Modèles hors fal.ai (#445)

Vérification des 14 modèles image/vidéo qui ne passent pas par fal.ai (`config/registry/base.json`) : registre contre adaptateur contre API du fournisseur. Pages lues le 27/11/2026. Un chiffre non confirmé par la documentation reste une estimation et ne justifie aucun changement de code.

| Modèle | Registre | Adaptateur | Fournisseur (source, 27/11/2026) | Suite |
|---|---|---|---|---|
| GPT Image 2, 2.5 Flare, 2.5 Sunburst (OpenAI) | 16 images | Corrigé : chaque image part dans sa propre partie `image[]` (avant, la clé écrasée n'envoyait que la dernière) | « For GPT image models, you can provide up to 16 images » ; parties `image[]` répétées en multipart. https://developers.openai.com/api/reference/resources/images | Corrigé, test `OpenAiImageReferencesTest` (1, 2 et 16 images). |
| Grok Image 2.0 (xAI) | 5 images | Plafond à 5 (avant : 3) | « Multi-image editing supports up to 5 source images in a single request ». https://docs.x.ai/docs/guides/image-generations | Corrigé ; au-delà de 5, refus avant réservation des crédits. |
| Grok Image (xAI) | 5 images (avant : 10) | Plafond à 5 | La page ne donne pas de limite par modèle : le 5 est la limite générale de l'édition multi-images. Le 10 n'est confirmé nulle part. | Registre aligné sur 5 (cohérent avec l'adaptateur). Limite propre à ce modèle : non confirmée. |
| Grok Video 1.5, Grok Video (xAI) | 14 et 7 images | Déjà traité, chiffres conformes à la doc | Voir #257, #258, #232, #443 | Inchangé ici. |
| Grok Video 1.5 Lite (xAI) | 1 image | Déjà traité | Le modèle figure au tableau des prix de https://docs.x.ai/docs/models (0,020 $/s), mais aucune limite d'images de référence n'y est donnée | Non confirmé, inchangé. |
| SD Core (Stability) | aucune | aucune | « Our primary service for text-to-image generation » ; champs : `prompt`, `aspect_ratio`, `negative_prompt`, `seed`, `style_preset`, `output_format`, aucun champ image. https://docs.stability.ai/api-reference/generate/stable-image-core.md | Rien à brancher : le fournisseur n'accepte pas d'image de référence. |
| ClipDrop | aucune | aucune | Le seul paramètre est `prompt` (« max length of a 1000 characters »). https://clipdrop.co/apis/docs/text-to-image | Rien à brancher : même raison. |
| SD Ultra (Stability) | aucune | Branché : une image de départ (`image`, multipart avec nom de fichier et type) et `strength` | `image` : « The image to use as the starting point for the generation » (une seule, facultative). `strength` : plage 0 à 1, « A value of 0 would yield an image that is identical to the input » ; « The `strength` parameter is required when `image` is provided ». Formats jpeg, png, webp ; côtés de 64 à 16 384 px, au moins 4 096 px au total ; corps de requête limité à 10 MiB. https://docs.stability.ai/api-reference/generate/stable-image-ultra.md (lu le 27/11/2026) | Corrigé (décision du 27/11) : référence en Create, avec force. Carte avec 1 image (png, jpeg, webp, 10 Mo) et un réglage « Image Strength » 0 à 1 (0,5 envoyé si l'utilisateur n'en choisit pas, puisque le fournisseur l'exige). Le registre n'a pas de condition « image jointe » : le réglage est donc toujours visible en Create et n'est envoyé qu'avec une image. Ce n'est pas un modèle Edit : la carte ne déclare ni `image.edit` ni `image-edit`. Au-delà d'une image, une force hors de 0 à 1, ou une image source de la bibliothèque (`source_image_url` / `source_image_object_key`) : refus avant réservation des crédits. Tests `StabilityUltraReferenceTest`, `StabilityUltraReferenceInputTest`, `tests/js/sd-ultra-not-an-edit-model.test.js`. |
| SDXL 1.0 (`stable-diffusion-xl-1024-v1-0`) | aucune | aucune | Le fournisseur propose `/v1/generation/{engine_id}/image-to-image` (multipart : `init_image`, `init_image_mode`, `image_strength`, `step_schedule_start`, `step_schedule_end`) ; la page précise « Only **Version 1** engines will work with this endpoint ». https://docs.stability.ai/api-reference/sdxl-10/image-to-image-with-prompt.md (lu le 27/11/2026) | Non branché (décision du 27/11). Raison : c'est l'API v1 par moteur, d'une forme de requête différente de Stable Image (champs `init_image` et `image_strength` au lieu de `image` et `strength`, deux modes de contrôle), alors que l'adaptateur n'envoie ici que du texte vers image en JSON. Non confirmé : la page ne porte pas la mention « legacy » ou « deprecated », et elle ne donne aucun prix, donc l'écart de tarif avec le point d'accès texte vers image n'est pas vérifié. |
| Photon 1, Photon Flash 1 (Luma) | 1 image | 1 image (l'adaptateur envoie `modify_image_ref`) | « You can use up to 4 images as references » pour la référence d'image (`image_ref`). https://docs.lumalabs.ai/docs/image-generation ; la page ne distingue pas Photon 1 et Flash 1 | Écart trouvé (4 côté fournisseur, 1 côté registre) : ticket séparé (décision du 27/11), aucun code Luma touché ici. À vérifier dans ce ticket : l'adaptateur utilise `modify_image_ref`, pas `image_ref`. |

Prix de SD Ultra avec une image : 8 crédits Stability par résultat, soit 0,08 $ (« 1 credit = $0.01 »), sans tarif propre à l'image d'entrée : https://docs.stability.ai/pricing (lu le 27/11/2026). Le tarif du registre (`sd-ultra`, un taux par image) ne dépend pas des images : le test vérifie que la réservation est la même avec et sans image. Non confirmé par la documentation : si `aspect_ratio` est ignoré quand `image` est fourni (la page ne le dit pas) ; l'adaptateur continue de l'envoyer comme avant.

Hors ticket, constaté : l'action Edit d'un résultat envoie `source_image_id`, que `ImagesApi` transforme en `source_image_url` / `source_image_object_key`, champs que seul l'adaptateur fal.ai lit. Les modèles OpenAI, xAI et Luma déclarés pour l'édition ont le même écart sur `main` (la source est ignorée). Non traité ici ; c'est pourquoi SD Ultra n'est pas déclaré pour l'édition.

Générations réelles du 27/11/2026 : voir la section ci-dessous.

### Générations réelles (27/11/2026)

| Appel | Résultat |
|---|---|
| a. OpenAI, 2 références | Non lancé : aucune clé accessible depuis le worktree (voir ci-dessous). |
| b. Grok Image, 5 références | Non lancé : même raison. |
| c. Grok Image, 6 références | Vérifié en réel le 27/11 : l'adaptateur refuse (« xAI accepts at most 5 reference images. ») avant toute réservation ; le client HTTP de test a reçu 0 requête. Gratuit. |
| d. SD Ultra, 1 référence et `strength` | Non lancé : même raison. |

Les clés des fournisseurs sont des options d'administration (`option.openai.api_key`, `option.xai.api_key`, `option.stabilityai.api_key`) lues dans la base MySQL de la pile Docker du propriétaire, que le `.env` du worktree désigne par 127.0.0.1:3306 ; ce port ne répond pas depuis l'hôte. Rien d'autre n'a été tenté.
