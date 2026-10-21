# Consigne commune : inventaire des fonctionnalités de Portia

Portia est une plateforme d'IA pour une agence (socle 5.1 personnalisé). Dépôt : lagenceX/portia (en ligne sur recette.avatawork.com). Dans tout texte destiné aux utilisateurs, le produit s'appelle « Portia » (jamais « Avatawork » ni le nom du socle, sauf libellé exact affiché à l'écran).

Mission : l'inventaire COMPLET, au détail près, des fonctionnalités de ton module, tel qu'un utilisateur ou un admin les voit aujourd'hui. Pour chaque fonctionnalité :
- **Quoi** : nom tel qu'affiché à l'écran (libellé français du catalogue locale/fr-FR si présent, sinon le libellé anglais entre guillemets) ;
- **Pourquoi** : à quoi ça sert concrètement pour quelqu'un de l'agence (une phrase, exemple métier si utile) ;
- **Comment** : où on la trouve et les gestes (menu, bouton, options et leurs valeurs, limites, coût en crédits si connu) ;
- **Qui** : tout utilisateur / selon forfait / admin seulement, si c'est conditionné.

Méthode, obligatoire : vérifie dans le code (templates Twig dans resources/, JS dans resources/, contrôleurs/handlers dans src/ et extra/extensions, registre des modèles, catalogue locale/fr-FR/*.po). Le cahier de recette du module (docs/recette/<module>.json, rédigé le 11/10 depuis le code) est un bon point de départ mais NE SUFFIT PAS : cherche aussi les options, menus contextuels, raccourcis, réglages avancés, états vides, limites, exports, partages qu'il ne couvre pas. Ne rien inventer : si un élément est dans le code mais caché ou désactivé (drapeau, forfait, admin), dis-le. Si un doute subsiste, marque « (à vérifier à l'écran) ».

Ne modifie AUCUN fichier du dépôt. N'utilise pas le navigateur. Pas de commande réseau.

Sortie : écris ton résultat en Markdown français dans le fichier indiqué, avec cette forme :

```
## <Nom du module>
<Une phrase : à quoi sert le module et pour qui.>
Accès : <où il est dans la navigation, URL relative>

### <Sous-partie (ex. « Écrire et envoyer un message »)>
- **<Fonction>** — Pourquoi : … Comment : … [Qui : …]
...

### Limites et points à savoir
- …
### Écarts relevés (bugs, textes en anglais, incohérences vus dans le code)
- …
```

Français soigné, phrases courtes, pas de jargon technique dans Pourquoi/Comment (pas de noms de classes ; les chemins de fichiers seulement dans « Écarts relevés »). Exhaustif mais sans remplissage. Termine ta réponse par une ligne : le chemin du fichier écrit et le nombre de fonctionnalités listées.
