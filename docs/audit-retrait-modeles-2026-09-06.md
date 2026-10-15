# Audit et retrait des modèles — 6 septembre 2026

## Résultat local

Branche vérifiée : `refonte/styles`. Le registre effectif passe de **209 à 181 entrées**, soit **28 fiches retirées**. L’inventaire exhaustif avant/après, par service, figure dans [le relevé JSON](audit-retrait-modeles-2026-09-06.json). Ce décompte inclut les capacités internes et les alias OpenRouter ; ce n’est pas un nombre de modèles fournisseur uniques.

L’audit porte sur tous les services du registre, leurs imports et les références exécutables dans les forfaits, options, assistants, voix, modèles de prompts, chatbots et veilles. Il distingue une dépréciation attestée d’un modèle simplement ancien ou absent d’une réponse de métadonnées. Aucun appel de génération n’a été effectué.

## Retraits du catalogue actuel

| Service | Retirés | Motif et source primaire |
|---|---|---|
| OpenAI | `sora-2`, `sora-2-pro`, `gpt-image-1`, `gpt-image-1-mini`, `gpt-image-1.5`, `o4-mini`, `o3-mini`, `o1`, `gpt-4.1-nano`, `gpt-4-turbo`, `gpt-4`, `gpt-3.5-turbo` | Dépréciations annoncées, y compris lorsque l’arrêt est futur : [calendrier OpenAI](https://developers.openai.com/api/docs/deprecations), [catalogue](https://developers.openai.com/api/docs/models/all). |
| Anthropic | `claude-sonnet-4-0` | Alias Sonnet 4, retiré le 15 juin 2026 : [cycle de vie Claude](https://platform.claude.com/docs/en/about-claude/model-deprecations). |
| ElevenLabs | `eleven_monolingual_v1`, `eleven_multilingual_v1` | Retrait annoncé pour le 9 juillet 2026 : [changelog du 8 juin](https://elevenlabs.io/docs/changelog/2026/6/8). |
| Speechify | `simba-english`, `simba-multilingual` | Modèles legacy dépréciés : [documentation](https://docs.speechify.ai/tts/guides/concepts/models). GET authentifié `/v1/audio/models` : HTTP 200, `deprecated: true` pour les deux ; Simba 3.0 et 3.2 sont non dépréciés. |
| Stability | `sd3-large`, `sd3-large-turbo`, `sd3-medium` | Anciens identifiants SD3 dépréciés et redirigés vers SD3.5 : [référence API](https://platform.stability.ai/docs/api-reference). |
| Luma | `luma/ray-2`, `luma/ray-flash-2` | Retrait de la famille Ray 2 à la suite de son annonce de dépréciation : [information officielle Luma](https://lumalabs.ai/llm-info). La documentation API conserve encore des exemples Ray 2/Flash ; le retrait de Flash applique ici l’annonce à cette famille. |
| fal.ai | `decart/lucy-14b`, `fal-ai/imagen3`, `fal-ai/imagen3/fast`, `fal-ai/veo2`, `fal-ai/veo3`, `fal-ai/veo3/fast` | `metadata.status = deprecated`, neuf endpoints pour six fiches : [API des modèles](https://api.fal.ai/v1/models), [relevé détaillé](canva-fal-endpoints-2026-09-06.json). |

Les versions historiques connues d’OpenAI et Claude sont également bloquées, ainsi que les anciens identifiants Grok de la [migration du 15 mai](https://docs.x.ai/developers/migration/may-15-retirement) et les previews Gemini arrêtées du [calendrier Google](https://ai.google.dev/gemini-api/docs/deprecations?hl=en). Cela empêche leur réintroduction par import ou par une configuration ancienne. Ces identifiants supplémentaires n’ajoutent pas de retrait aux 28 fiches du catalogue courant.

## Services conservés et limites de preuve

- **Cohere :** les alias locaux `command-r` et `command-r-plus` sont traduits par les adaptateurs en versions `08-2024`, encore disponibles. Ils ne désignent pas les alias fournisseur dépréciés. [Modèles Cohere](https://docs.cohere.com/docs/models), [dépréciations](https://docs.cohere.com/docs/deprecations).
- **xAI :** les trois fiches courantes ne correspondent pas aux huit identifiants retirés en mai ; conservation. Les anciens droits devenus orphelins sont supprimés.
- **OpenRouter :** contrôle des identifiants explicites et des routes configurées ; les alias dynamiques et Fusion restent présents. Leur fournisseur réel peut évoluer : cet audit ne garantit pas la disponibilité permanente de chaque résolution.
- **Google Cloud TTS, Azure TTS, Clipdrop :** aucune dépréciation établie pour les entrées présentes ; conservation. Les niveaux de voix ne doivent pas être assimilés aux anciens modèles Gemini.
- **Luma Photon / Photon Flash :** les modèles restent documentés dans l’[API image](https://docs.lumalabs.ai/docs/image-generation). La disparition du produit séparé Photon ne prouve pas l’arrêt de ces identifiants API ; conservation.
- **Speechify Turbo :** absent de la liste API retournée, qui ne contient que les deux legacy et Simba 3.0/3.2. Sa dépréciation n’est pas attestée par une source primaire consultée ; conservé avec disponibilité non confirmée. Aucun remplacement automatique par Simba 3.x.
- **fal.ai :** 145 endpoints image/vidéo examinés : 126 actifs, 9 dépréciés, 7 sans statut et 3 absents des métadonnées. Les 7 endpoints audio supplémentaires sont tous explicitement actifs. Les 10 résultats indéterminés sont conservés : Seedream 5 Lite, ancien Flux Pro, Topaz image/vidéo, Reve et les trois endpoints Imagen4 Preview. Une absence de métadonnées ne constitue pas une preuve de dépréciation. Le retrait d’Imagen4 dans l’API Gemini n’est pas extrapolé à fal.ai.

L’audit est exhaustif sur l’inventaire local, mais ne vaut pas certification de fonctionnement des 181 entrées restantes. Les cas indéterminés ci-dessus nécessitent une confirmation fournisseur ou un essai séparé autorisé.

## Protection et nettoyage

`RetiredModelPolicy` centralise les retraits et reconnaît les alias OpenRouter/OpenAI/Anthropic/Google/xAI, les snapshots datés et les endpoints dérivés. Le registre filtre à la lecture, à l’import et à l’écriture. Une fiche renommée pointant vers une route retirée est également exclue, ainsi qu’une fiche marquée `attributes.deprecated: true`.

La factory refuse un modèle retiré avant instanciation/appel fournisseur. Les droits du workspace refusent aussi ces modèles, même sans restriction de forfait. Les forfaits conservent la distinction entre liste vide (aucun modèle) et `null` (tous les modèles autorisés). Les choix explicites retirés sont vidés et nécessitent un nouveau choix ; ils ne sont pas remplacés silencieusement. Les anciens replis internes non configurés vers GPT-3.5 deviennent GPT-4.1 Mini.

Commande reproductible :

```sh
php bin/console app:models:retire          # bilan uniquement
php bin/console app:models:retire --apply  # application locale
```

Application du 6 septembre : 2 forfaits, 8 snapshots de forfait, 149 voix désactivées et 2 options globales nettoyées. Un second complément a retiré les anciennes clés Grok/Gemini dans une de ces options. Dernier bilan : `rows: [], total: 0`. Les droits de forfait visant une clé absente du catalogue sont aussi supprimés ; ils sont qualifiés d’orphelins, pas nécessairement de dépréciés.

Les mises à jour SQL vérifient que la valeur lue n’a pas changé et s’exécutent en transaction. Le registre local utilise sa persistance atomique et chiffrée habituelle. La transaction SQL et l’écriture du fichier ne sont pas une transaction distribuée ; une erreur au commit SQL peut laisser le registre déjà filtré, puis la commande peut être relancée. Cette commande ne constitue pas une sauvegarde de restauration.

Les résultats, messages, identifiants de modèles historiques et données de facturation restent lisibles. Avant/après : bibliothèque **49**, messages **92**, réservations de crédits **27**, voix **181**. Les voix retirées sont inactives, leurs lignes ne sont pas détruites. Les projets Canva existants conservent leurs médias et leurs sélections enregistrées ; une sélection indisponible doit être corrigée avant une nouvelle génération.

## Validation

- PHPUnit IA : **733 tests, 14 117 assertions**, réussis.
- PHPUnit Shared : **91 tests, 234 assertions**, réussis ; contrôle ciblé final du registre chiffré : **4 tests, 9 assertions**.
- PHPUnit Billing : **98 tests, 255 assertions**, réussis.
- PHPUnit Watch : **185 tests, 685 assertions**, réussis.
- PHPUnit VisualStudio : **14 tests, 61 assertions**, réussis.
- Vitest : les **60 tests des dix suites Canva** réussissent ; les trois suites imposées exécution/partage/heavy-features réussissent aussi (**16 tests**).
- Audit statique fal.ai : **103 fiches productisées** valides. Avertissement restant : `fal-ai/object-removal` implémente `mask` sans le déclarer dans `optional_inputs`. L’audit statique examine désormais le catalogue versionné, sans interpréter le registre privé chiffré comme un JSON de modèles en clair.
- `npm run build` réussi ; avertissements existants sur `::highlight` et la taille de certains bundles. Purge limitée à `var/cache/@*`, chemins Windows contrôlés.
- Chrome réel sur HTTPS : projet « Recette Canva 2026-09-06 » rechargé ; aperçus image/vidéo conservés ; recherche Lucy et Sora : **0 modèle** ; recherche Veo : **Veo 3.1 et Veo 3.1 Fast uniquement**. Contrôle du rendu du projet et du sélecteur à l’écran. Aucune génération déclenchée.

Aucun crédit supplémentaire consommé ou réservé. Le bilan de recette fournisseur précédent reste inchangé : **462 confirmés + 725,45 réservés = 1 187,45 / 6 000 crédits**. Pas de fusion ni publication. Le nettoyage de données est appliqué uniquement à l’environnement local ; les autres environnements nécessiteront la commande après déploiement autorisé.
