# Schéma d'un cahier de recette (version tutoriel)

Un cahier est un fichier `<module>.json` rendu par `template.html` (`node docs/recette/build.mjs <module>`). Les testeurs le lisent comme un tutoriel, le déroulent, puis forment les autres utilisateurs. Chaque rubrique et chaque geste doit donc expliquer pourquoi il existe.

```
{
  "id": "image",
  "title": "Studio Image",
  "hook": "…",           // 1 à 2 phrases motivantes, affichées en tête (l'intro longue est repliée)
  "cost": "Coût : …",    // pastille courte
  "kit": ["…"],          // 2 ou 3 choses à préparer
  "warn": "…",           // une seule consigne à retenir
  "intro": "…",          // commence par à quoi sert le module dans le travail réel d'une agence, puis ce que le testeur apprendra
  "prereq": "…",
  "phases": [{
    "id": "p1", "title": "…", "lead": "…",
    "why": "…",          // NOUVEAU. À quoi sert cette rubrique, dans quelle situation de travail on y va (2 à 3 phrases)
    "steps": [{
      "id": "1.1", "title": "…",
      "why": "…",        // NOUVEAU. À quoi ça sert (2 à 4 phrases) : la situation réelle, ce que ça apporte, ce que ça évite, quand préférer autre chose
      "how": [           // CHANGÉ. Chaque geste est un objet
        { "do": "Cliquez sur « Nouvelle conversation ».", "why": "Pour repartir d'un écran vide : l'IA ne garde pas le contexte de l'échange précédent." }
      ],
      "tip": "…",        // astuce de prise en main rapide
      "say": "…",        // NOUVEAU. La phrase à retenir pour former d'autres personnes (1 phrase, commence par un verbe ou « Quand… »)
      "what": "…",       // ce que le testeur vérifie (reste la partie « test »)
      "more": ["…"],     // pistes pour sortir du chemin heureux
      "expect": "…",
      "shot": "1.1" | null   // INCHANGÉ : ne pas modifier les clés shot existantes
    }]
  }],
  "missions": [{ "id": "x1", "title": "…", "text": "…" }]
}
```

Affichage (12/10) : une étape montre d'emblée le titre, `say` en une ligne, les gestes `do` numérotés, la capture, `expect` et les boutons d'avis ; `why`, les `why` de chaque geste, `tip`, `what` et `more` sont dans le volet « Comprendre, astuce et pistes ». Le commentaire n'apparaît qu'après un choix d'avis. Le `why` d'une rubrique est replié aussi.

Le gabarit accepte encore des gestes écrits comme simples chaînes, mais tous doivent maintenant être des objets `{do, why}`.
