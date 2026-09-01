<?php

declare(strict_types=1);

return [
    'families' => [
        'Idée et brief',
        'Recherche et audience',
        'Stratégie éditoriale',
        'Articles et blog',
        'SEO et search content',
        'Réseaux sociaux organiques',
        'Vidéo et scripts',
        'E-mail et newsletter',
        'Publicité et creative',
        'Landing pages et web copy',
        'Produit et e-commerce content',
        'Brand content et messaging',
        'Réutilisation et déclinaisons',
        'Réécriture et optimisation',
        'Performance et reporting',
        'Outils spéciaux de contenu',
    ],
    'special_family' => 'Outils spéciaux de contenu',
    'entries' => [
        [
            'family' => 'Idée et brief',
            'source_title' => "Idées de contenus",
        ],
        [
            'family' => 'Idée et brief',
            'source_title' => "Idées d'articles et de blogs",
        ],
        [
            'family' => 'Idée et brief',
            'source_title' => "Inspirations pour la newsletter",
        ],
        [
            'family' => 'Idée et brief',
            'source_title' => "Trouver des idées de contenu à publier",
        ],
        [
            'family' => 'Idée et brief',
            'source_title' => "Ranger mes idées et notes",
            'title' => "Transformer une idée en brief de contenu",
            'description' => "Transformez une idée brute, des notes ou un brouillon en brief clair et exploitable pour produire du contenu.",
        ],
        [
            'family' => 'Idée et brief',
            'title' => "Clarifier une demande",
            'description' => "Transformez une demande floue en objectif, livrable, audience et contraintes claires.",
            'image' => 'help-circle',
            'color' => '#2563EB',
            'template' => <<<'PROMPT'
Clarifiez la demande suivante : { demande | multiline | placeholder: Décrivez la demande ou l'idée de départ | info: Copiez la demande telle quelle, même si elle est encore floue. }

Retournez :
- l'objectif principal
- le contenu à produire
- l'audience
- les contraintes importantes
- les informations manquantes
- une reformulation claire et exploitable

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Idée et brief',
            'title' => "Créer un brief éditorial",
            'description' => "Structurez un sujet en brief éditorial clair avant rédaction.",
            'image' => 'clipboard-text',
            'color' => '#0F766E',
            'template' => <<<'PROMPT'
Créez un brief éditorial à partir du sujet suivant : { sujet | multiline | placeholder: Décrivez le sujet, le contexte et le résultat attendu | info: Donnez le maximum d'éléments utiles. }

Le brief doit contenir :
- objectif du contenu
- audience
- angle éditorial
- message clé
- points à traiter
- ton recommandé
- format recommandé
- call-to-action suggéré

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Idée et brief',
            'title' => "Définir l'objectif d'un contenu",
            'description' => "Clarifiez le rôle exact d'un contenu avant de le produire.",
            'image' => 'target-arrow',
            'color' => '#7C3AED',
            'template' => <<<'PROMPT'
À partir de ce contexte : { contexte | multiline | placeholder: Décrivez le contenu à produire et son contexte | info: Expliquez ce que vous voulez obtenir. }

Définissez clairement :
- l'objectif principal du contenu
- l'action attendue du lecteur
- l'audience prioritaire
- le bon format
- les critères de réussite

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Idée et brief',
            'title' => "Définir l'angle éditorial",
            'description' => "Trouvez l'angle le plus intéressant pour traiter un sujet.",
            'image' => 'direction-sign',
            'color' => '#EA580C',
            'template' => <<<'PROMPT'
Trouvez les meilleurs angles éditoriaux pour traiter ce sujet : { sujet | multiline | placeholder: Décrivez le sujet principal | info: Ajoutez le contexte si utile. }

Proposez :
- 5 angles éditoriaux distincts
- pour chaque angle : promesse, audience, format recommandé
- l'angle le plus fort à prioriser

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Recherche et audience',
            'source_title' => "Analyser les tendances du secteur",
        ],
        [
            'family' => 'Recherche et audience',
            'source_title' => "Analyse concurrentielle",
        ],
        [
            'family' => 'Recherche et audience',
            'source_title' => "Analyse du comportement des consommateurs",
            'title' => "Analyser le comportement des consommateurs",
        ],
        [
            'family' => 'Recherche et audience',
            'source_title' => "Création de la personnalité du client",
            'title' => "Créer un persona client",
        ],
        [
            'family' => 'Recherche et audience',
            'source_title' => "Réfléchissez aux points douloureux",
            'title' => "Identifier les points douloureux",
        ],
        [
            'family' => 'Recherche et audience',
            'source_title' => "Extracteur de mots-clés",
            'title' => "Extraire des mots-clés",
        ],
        [
            'family' => 'Recherche et audience',
            'title' => "Identifier l'intention de recherche",
            'description' => "Déduisez l'intention réelle derrière une requête ou un sujet SEO.",
            'image' => 'search',
            'color' => '#2563EB',
            'template' => <<<'PROMPT'
Analysez cette requête ou ce sujet : { requete | placeholder: Entrez une requête, un mot-clé ou un sujet | info: Ajoutez le contexte si utile. }

Identifiez :
- l'intention de recherche principale
- les attentes du lecteur
- le bon type de contenu à produire
- les angles à privilégier
- les erreurs à éviter

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Recherche et audience',
            'title' => "Identifier les questions de l'audience",
            'description' => "Listez les vraies questions que l'audience se pose sur un sujet.",
            'image' => 'message-question',
            'color' => '#0F766E',
            'template' => <<<'PROMPT'
À partir de ce sujet : { sujet | multiline | placeholder: Décrivez le sujet ou l'offre | info: Ajoutez le contexte métier si nécessaire. }

Identifiez les questions que l'audience se pose avant d'agir, d'acheter ou de se renseigner davantage.

Retournez :
- les questions de découverte
- les questions de comparaison
- les objections implicites
- les questions à traiter en priorité dans le contenu

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Recherche et audience',
            'title' => "Identifier les objections de l'audience",
            'description' => "Faites remonter les objections et freins qui bloquent l'engagement.",
            'image' => 'shield-question',
            'color' => '#7C3AED',
            'template' => <<<'PROMPT'
À partir de cette offre, ce sujet ou ce contenu : { contexte | multiline | placeholder: Décrivez l'offre, le sujet ou la campagne | info: Ajoutez ce qui peut aider à comprendre le contexte. }

Listez :
- les objections les plus probables
- les freins cachés
- ce qui manque pour rassurer
- les contenus à produire pour lever ces freins

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Stratégie éditoriale',
            'source_title' => "Générer un calendrier de contenu",
        ],
        [
            'family' => 'Stratégie éditoriale',
            'source_title' => "Calendrier Social Pro™",
        ],
        [
            'family' => 'Stratégie éditoriale',
            'source_title' => "Clarifier la vision et la mission",
        ],
        [
            'family' => 'Stratégie éditoriale',
            'source_title' => "Formuler un message clair et impactant",
        ],
        [
            'family' => 'Stratégie éditoriale',
            'source_title' => "Propositions de valeur uniques",
            'title' => "Créer une proposition de valeur",
        ],
        [
            'family' => 'Stratégie éditoriale',
            'source_title' => "Développement de l'écosystème de marque",
            'title' => "Développer l'écosystème de marque",
        ],
        [
            'family' => 'Stratégie éditoriale',
            'title' => "Définir les piliers éditoriaux",
            'description' => "Structurez une ligne éditoriale autour de piliers cohérents et exploitables.",
            'image' => 'columns-3',
            'color' => '#2563EB',
            'template' => <<<'PROMPT'
Définissez les piliers éditoriaux pour : { marque | placeholder: Décrivez la marque, l'offre ou le projet | info: Ajoutez l'audience, le positionnement et les sujets clés. }

Retournez :
- 4 à 6 piliers éditoriaux
- le rôle de chaque pilier
- des exemples de contenus à produire pour chaque pilier
- le bon mix entre éducation, preuve, opinion et conversion

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Stratégie éditoriale',
            'title' => "Définir la voix de marque",
            'description' => "Formalisez la voix, le ton et les lignes de langage d'une marque.",
            'image' => 'brush',
            'color' => '#0F766E',
            'template' => <<<'PROMPT'
Définissez la voix de marque pour : { marque | multiline | placeholder: Décrivez la marque, son audience et son positionnement | info: Ajoutez des exemples si vous en avez. }

La réponse doit contenir :
- personnalité de la marque
- ton recommandé
- mots et expressions à privilégier
- formulations à éviter
- exemples de phrases typiques

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Stratégie éditoriale',
            'title' => "Transformer une offre en ligne éditoriale",
            'description' => "Transformez une offre commerciale en stratégie de contenus cohérente.",
            'image' => 'route-2',
            'color' => '#7C3AED',
            'template' => <<<'PROMPT'
Transformez cette offre en ligne éditoriale : { offre | multiline | placeholder: Décrivez l'offre, l'audience et la promesse | info: Ajoutez les canaux si vous les connaissez déjà. }

Retournez :
- le message central
- les angles éditoriaux prioritaires
- les formats recommandés
- les contenus à créer en priorité
- les call-to-action adaptés

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Articles et blog',
            'source_title' => "Générateur d'articles",
            'title' => "Rédiger un article",
        ],
        [
            'family' => 'Articles et blog',
            'source_title' => "Article de blog",
            'title' => "Rédiger un article de blog",
        ],
        [
            'family' => 'Articles et blog',
            'source_title' => "Article de blog ponctuel",
        ],
        [
            'family' => 'Articles et blog',
            'source_title' => "Aperçu du blog",
            'title' => "Créer un plan de blog",
        ],
        [
            'family' => 'Articles et blog',
            'source_title' => "Aperçus des articles",
            'title' => "Créer un plan d'article",
        ],
        [
            'family' => 'Articles et blog',
            'source_title' => "Introductions d'articles",
            'title' => "Rédiger une introduction d'article",
        ],
        [
            'family' => 'Articles et blog',
            'source_title' => "Paragraphe de conclusion de l'article de blog",
            'title' => "Rédiger une conclusion d'article",
        ],
        [
            'family' => 'Articles et blog',
            'source_title' => "Titres de blogs",
            'title' => "Trouver des titres de blog",
        ],
        [
            'family' => 'Articles et blog',
            'source_title' => "Article de blog – Titre et méta descriptions",
            'aliases' => ["Article de blog - Titre et méta descriptions"],
            'title' => "Titre et méta description d'article",
        ],
        [
            'family' => 'Articles et blog',
            'title' => "Créer un brief d'article de blog",
            'description' => "Préparez un brief de rédaction clair avant de lancer un article.",
            'image' => 'file-description',
            'color' => '#EA580C',
            'template' => <<<'PROMPT'
Créez un brief d'article de blog à partir de ce sujet : { sujet | multiline | placeholder: Décrivez le sujet, l'objectif et l'audience | info: Ajoutez les points à couvrir si vous les connaissez déjà. }

Retournez :
- le titre de travail
- l'objectif SEO ou business
- l'audience
- les points clés à traiter
- les questions à couvrir
- le call-to-action final

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'SEO et search content',
            'source_title' => "Réécrire avec des mots-clés",
        ],
        [
            'family' => 'SEO et search content',
            'source_title' => "Page d'accueil - Titre et méta descriptions",
            'aliases' => ["Page d’accueil - Titre et méta descriptions", "Page d’accueil – Titre et méta descriptions"],
        ],
        [
            'family' => 'SEO et search content',
            'source_title' => "Page produit – Titre et méta descriptions",
            'aliases' => ["Page produit - Titre et méta descriptions"],
        ],
        [
            'family' => 'SEO et search content',
            'source_title' => "Page Services – Titre et méta descriptions",
            'aliases' => ["Page Services - Titre et méta descriptions"],
        ],
        [
            'family' => 'SEO et search content',
            'source_title' => "Générateur de FAQ",
        ],
        [
            'family' => 'SEO et search content',
            'title' => "Créer un brief SEO",
            'description' => "Transformez un sujet ou mot-clé en brief SEO actionnable.",
            'image' => 'seo',
            'color' => '#2563EB',
            'template' => <<<'PROMPT'
Créez un brief SEO pour : { sujet | placeholder: Entrez le sujet ou le mot-clé principal | info: Ajoutez le contexte business si nécessaire. }

Le brief doit contenir :
- mot-clé principal
- variantes et mots-clés secondaires
- intention de recherche
- angle recommandé
- structure idéale du contenu
- questions à couvrir
- CTA recommandé

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'SEO et search content',
            'title' => "Construire un cluster thématique",
            'description' => "Organisez un sujet en cluster de contenus cohérents pour le SEO.",
            'image' => 'git-branch',
            'color' => '#0F766E',
            'template' => <<<'PROMPT'
Construisez un cluster thématique autour de : { sujet | multiline | placeholder: Décrivez la thématique à couvrir | info: Ajoutez la cible et le contexte métier si vous les connaissez. }

Retournez :
- une page pilier
- 6 à 12 contenus satellites
- le rôle de chaque contenu
- un ordre de publication recommandé

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'SEO et search content',
            'title' => "Optimiser un contenu pour l'intention de recherche",
            'description' => "Alignez un contenu sur l'intention réelle du lecteur.",
            'image' => 'search',
            'color' => '#7C3AED',
            'template' => <<<'PROMPT'
Optimisez ce contenu pour l'intention de recherche : { contenu | multiline | placeholder: Collez le contenu ou décrivez-le | info: Ajoutez le mot-clé ou la requête cible si disponible. }

Améliorez :
- l'alignement avec l'intention
- la structure
- la clarté
- les réponses aux attentes du lecteur
- la pertinence SEO globale

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Réseaux sociaux organiques',
            'source_title' => "Publication LinkedIn",
            'title' => "Rédiger un post LinkedIn",
        ],
        [
            'family' => 'Réseaux sociaux organiques',
            'source_title' => "Créer un carrousel clair et visuel",
        ],
        [
            'family' => 'Réseaux sociaux organiques',
            'source_title' => "Écrire un message qui capte l'attention jusqu'au bout",
            'aliases' => ["Écrire un message qui garde l'attention jusqu'au bout"],
        ],
        [
            'family' => 'Réseaux sociaux organiques',
            'source_title' => "Ecrire un post pour être vu / partagé sur les RS",
            'title' => "Écrire un post à fort potentiel de partage",
            'aliases' => ["Écrire un post pour être vu / partagé sur les RS"],
        ],
        [
            'family' => 'Réseaux sociaux organiques',
            'source_title' => "Écrire un post pour parler d'un sujet personnel",
        ],
        [
            'family' => 'Réseaux sociaux organiques',
            'source_title' => "Idées de contenus pour les RS",
            'title' => "Trouver des idées de contenus pour les réseaux sociaux",
        ],
        [
            'family' => 'Réseaux sociaux organiques',
            'source_title' => "Légendes Instagram",
            'title' => "Rédiger des légendes Instagram",
        ],
        [
            'family' => 'Réseaux sociaux organiques',
            'source_title' => "Machine à tweeter",
            'title' => "Rédiger un thread X / Twitter",
        ],
        [
            'family' => 'Réseaux sociaux organiques',
            'source_title' => "Titre et description de l'épingle Pinterest",
            'aliases' => ["Titre et description de l'épingle Pinterest", "Titre et description de l’epingle Pinterest"],
        ],
        [
            'family' => 'Réseaux sociaux organiques',
            'title' => "Créer un post éducatif",
            'description' => "Transformez un sujet en post pédagogique et utile à lire.",
            'image' => 'school',
            'color' => '#2563EB',
            'template' => <<<'PROMPT'
Rédigez un post éducatif à partir de : { sujet | multiline | placeholder: Décrivez le sujet ou la leçon à transmettre | info: Ajoutez l'audience si utile. }

Le post doit :
- être clair et concret
- transmettre une vraie valeur
- rester facile à lire
- se terminer par un CTA léger

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Réseaux sociaux organiques',
            'title' => "Créer un post storytelling",
            'description' => "Transformez une idée ou une expérience en post narratif captivant.",
            'image' => 'sparkles',
            'color' => '#0F766E',
            'template' => <<<'PROMPT'
Rédigez un post storytelling à partir de : { histoire | multiline | placeholder: Décrivez l'expérience, l'anecdote ou la situation de départ | info: Ajoutez la leçon ou le message si vous l'avez. }

Le post doit contenir :
- un hook fort
- la situation de départ
- le moment clé
- la leçon à retenir
- un CTA simple

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Vidéo et scripts',
            'source_title' => "Script TikTok",
        ],
        [
            'family' => 'Vidéo et scripts',
            'source_title' => "Script vidéo Facebook",
        ],
        [
            'family' => 'Vidéo et scripts',
            'source_title' => "Écrire un script vidéo simple et efficace",
        ],
        [
            'family' => 'Vidéo et scripts',
            'source_title' => "Description de la vidéo YouTube",
        ],
        [
            'family' => 'Vidéo et scripts',
            'source_title' => "Script de Publicité",
        ],
        [
            'family' => 'Vidéo et scripts',
            'title' => "Créer un hook vidéo",
            'description' => "Générez des hooks vidéo qui captent l'attention immédiatement.",
            'image' => 'bolt',
            'color' => '#EA580C',
            'template' => <<<'PROMPT'
Créez 10 hooks vidéo pour : { sujet | placeholder: Décrivez le sujet ou la promesse de la vidéo | info: Ajoutez le canal si vous le connaissez. }

Les hooks doivent :
- capter l'attention rapidement
- être clairs
- donner envie de regarder la suite

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Vidéo et scripts',
            'title' => "Transformer un article en script vidéo",
            'description' => "Adaptez un article ou un texte long en script vidéo clair et rythmé.",
            'image' => 'transform',
            'color' => '#7C3AED',
            'template' => <<<'PROMPT'
Transformez ce contenu en script vidéo : { contenu | multiline | placeholder: Collez l'article ou le texte source | info: Ajoutez le format ou la durée si vous la connaissez. }

Le script doit :
- garder l'idée centrale
- rester fluide à l'oral
- être rythmé
- inclure une ouverture forte et une conclusion claire

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Vidéo et scripts',
            'title' => "Créer un plan de vidéo longue",
            'description' => "Préparez la structure d'une vidéo longue ou d'une masterclass.",
            'image' => 'video',
            'color' => '#2563EB',
            'template' => <<<'PROMPT'
Créez le plan d'une vidéo longue à partir de : { sujet | multiline | placeholder: Décrivez le sujet, l'objectif et l'audience | info: Ajoutez la durée visée si vous la connaissez. }

Retournez :
- le déroulé global
- les grandes parties
- les points clés à couvrir
- la progression logique
- le CTA final

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Vidéo et scripts',
            'title' => "Adapter un script à plusieurs durées",
            'description' => "Déclinez une même idée vidéo en formats courts, moyens et longs.",
            'image' => 'resize',
            'color' => '#0F766E',
            'template' => <<<'PROMPT'
Adaptez ce script ou cette idée vidéo à plusieurs durées : { script | multiline | placeholder: Collez le script ou décrivez l'idée source | info: Ajoutez le canal si utile. }

Retournez des versions adaptées pour :
- 15 secondes
- 30 secondes
- 60 secondes
- 3 minutes

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'E-mail et newsletter',
            'source_title' => "Newsletter des actualités récentes",
        ],
        [
            'family' => 'E-mail et newsletter',
            'source_title' => "Rédacteur d'e-mails",
        ],
        [
            'family' => 'E-mail et newsletter',
            'source_title' => "Rédaction d'email pro",
        ],
        [
            'family' => 'E-mail et newsletter',
            'source_title' => "Générateur de sujet d'e-mail",
        ],
        [
            'family' => 'E-mail et newsletter',
            'source_title' => "Créer une série de 3 emails efficaces",
        ],
        [
            'family' => 'E-mail et newsletter',
            'source_title' => "Rédacteur d'email de prospection",
        ],
        [
            'family' => 'E-mail et newsletter',
            'source_title' => "E-mails froids personnalisés",
        ],
        [
            'family' => 'E-mail et newsletter',
            'title' => "Créer une newsletter evergreen",
            'description' => "Rédigez une newsletter qui reste pertinente dans le temps.",
            'image' => 'mail',
            'color' => '#2563EB',
            'template' => <<<'PROMPT'
Rédigez une newsletter evergreen à partir de : { sujet | multiline | placeholder: Décrivez le sujet, l'objectif et l'audience | info: Ajoutez la promesse principale si utile. }

La newsletter doit comporter :
- un objet suggéré
- une accroche
- le corps principal
- un CTA final

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'E-mail et newsletter',
            'title' => "Transformer un contenu en newsletter",
            'description' => "Adaptez un contenu existant en newsletter claire et engageante.",
            'image' => 'arrow-autofit-content',
            'color' => '#0F766E',
            'template' => <<<'PROMPT'
Transformez ce contenu en newsletter : { contenu | multiline | placeholder: Collez l'article, le post ou les notes sources | info: Ajoutez le contexte si nécessaire. }

La newsletter doit :
- garder l'idée centrale
- rester concise
- être agréable à lire
- se terminer par un CTA utile

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'E-mail et newsletter',
            'title' => "Créer une séquence nurture email",
            'description' => "Préparez une séquence e-mail de contenu pour nourrir la relation.",
            'image' => 'mail-forward',
            'color' => '#7C3AED',
            'template' => <<<'PROMPT'
Créez une séquence nurture email à partir de : { contexte | multiline | placeholder: Décrivez l'offre, l'audience et l'objectif de la séquence | info: Ajoutez le nombre d'emails si vous le connaissez. }

Retournez :
- 3 à 5 emails
- l'objectif de chaque email
- le message principal
- le CTA final de chaque email

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Publicité et creative',
            'source_title' => "Publicité Facebook",
        ],
        [
            'family' => 'Publicité et creative',
            'source_title' => "Facebook Ad (PAS)",
        ],
        [
            'family' => 'Publicité et creative',
            'source_title' => "Annonces Google",
        ],
        [
            'family' => 'Publicité et creative',
            'source_title' => "Publicités LinkedIn",
        ],
        [
            'family' => 'Publicité et creative',
            'source_title' => "Annonces à image unique LinkedIn",
        ],
        [
            'family' => 'Publicité et creative',
            'source_title' => "Annonces textuelles LinkedIn",
        ],
        [
            'family' => 'Publicité et creative',
            'source_title' => "Description de l'annonce LinkedIn",
        ],
        [
            'family' => 'Publicité et creative',
            'source_title' => "Titre de l'annonce LinkedIn",
        ],
        [
            'family' => 'Publicité et creative',
            'source_title' => "Rédiger une publicité longue et persuasive",
        ],
        [
            'family' => 'Publicité et creative',
            'source_title' => "Améliorer un message publicitaire",
        ],
        [
            'family' => 'Publicité et creative',
            'source_title' => "Rédiger un brief publicitaire clair",
        ],
        [
            'family' => 'Publicité et creative',
            'source_title' => "Trouver des titres publicitaires percutants",
        ],
        [
            'family' => 'Landing pages et web copy',
            'source_title' => "Copie de la page de destination",
        ],
        [
            'family' => 'Landing pages et web copy',
            'source_title' => "Rédacteur de titres de page de destination",
        ],
        [
            'family' => 'Landing pages et web copy',
            'source_title' => "Sous-titre du site Web",
        ],
        [
            'family' => 'Landing pages et web copy',
            'source_title' => "Appel à l'action",
        ],
        [
            'family' => 'Landing pages et web copy',
            'source_title' => "Générateur de sous-titres",
        ],
        [
            'family' => 'Landing pages et web copy',
            'source_title' => "Présenter ce que je fais de manière attirante",
        ],
        [
            'family' => 'Landing pages et web copy',
            'title' => "Créer une hero section de site",
            'description' => "Rédigez la zone héro d'un site ou d'une landing page.",
            'image' => 'browser',
            'color' => '#2563EB',
            'template' => <<<'PROMPT'
Créez une hero section de site pour : { offre | multiline | placeholder: Décrivez l'offre, l'audience et la promesse | info: Ajoutez le ton souhaité si vous le connaissez. }

Retournez :
- un titre principal
- un sous-titre
- 3 bénéfices clés
- un CTA principal
- un CTA secondaire si utile

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Landing pages et web copy',
            'title' => "Créer une page service",
            'description' => "Structurez et rédigez le contenu d'une page service.",
            'image' => 'file-text',
            'color' => '#0F766E',
            'template' => <<<'PROMPT'
Créez le contenu d'une page service pour : { service | multiline | placeholder: Décrivez le service, l'audience et la promesse | info: Ajoutez les objections et preuves si vous les avez. }

La page doit contenir :
- titre
- promesse
- bénéfices
- déroulé
- preuves
- CTA

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Landing pages et web copy',
            'title' => "Créer une page À propos",
            'description' => "Racontez la marque ou l'entreprise de façon claire et engageante.",
            'image' => 'user-square-rounded',
            'color' => '#7C3AED',
            'template' => <<<'PROMPT'
Créez une page À propos à partir de : { marque | multiline | placeholder: Décrivez l'entreprise, la mission, l'histoire et la personnalité | info: Ajoutez les éléments que vous souhaitez absolument voir apparaître. }

La page doit inclure :
- présentation
- histoire
- mission
- valeurs
- preuve de crédibilité
- conclusion

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Produit et e-commerce content',
            'source_title' => "Descriptions des produits",
        ],
        [
            'family' => 'Produit et e-commerce content',
            'source_title' => "Descriptions des produits Amazon",
        ],
        [
            'family' => 'Produit et e-commerce content',
            'source_title' => "Caractéristiques du produit Amazon",
        ],
        [
            'family' => 'Produit et e-commerce content',
            'source_title' => "Titres de produits Amazon",
        ],
        [
            'family' => 'Produit et e-commerce content',
            'source_title' => "Brochure produit",
        ],
        [
            'family' => 'Produit et e-commerce content',
            'source_title' => "Générateur de nom de produit",
        ],
        [
            'family' => 'Produit et e-commerce content',
            'source_title' => "Caractéristiques-Avantages-Bénéfices",
        ],
        [
            'family' => 'Produit et e-commerce content',
            'source_title' => "Google Mon entreprise – Description du produit",
            'title' => "Rédiger une description produit Google Business Profile",
            'aliases' => ["Google My Business – Description du produit", "Google Mon entreprise - Description du produit"],
        ],
        [
            'family' => 'Produit et e-commerce content',
            'source_title' => "Google My Business – Publication d'événement",
            'title' => "Rédiger une publication d'événement Google Business Profile",
            'aliases' => ["Google My Business - Publication d'événement"],
        ],
        [
            'family' => 'Produit et e-commerce content',
            'source_title' => "Google My Business – Publication d'offre",
            'title' => "Rédiger une publication d'offre Google Business Profile",
            'aliases' => ["Google My Business - Publication d'offre"],
        ],
        [
            'family' => 'Produit et e-commerce content',
            'title' => "Créer une fiche produit premium",
            'description' => "Rédigez une fiche produit plus riche, claire et convaincante.",
            'image' => 'shopping-bag',
            'color' => '#EA580C',
            'template' => <<<'PROMPT'
Créez une fiche produit premium pour : { produit | multiline | placeholder: Décrivez le produit, sa cible et ses avantages | info: Ajoutez les preuves, différenciants et objections si vous les avez. }

La fiche doit contenir :
- titre
- promesse
- description
- bénéfices
- éléments de réassurance
- CTA

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Brand content et messaging',
            'source_title' => "Rédacteur Branding Personel",
            'title' => "Travailler son personal branding",
        ],
        [
            'family' => 'Brand content et messaging',
            'source_title' => "Rédacteur Corporate Branding",
            'title' => "Rédiger un message de marque corporate",
        ],
        [
            'family' => 'Brand content et messaging',
            'source_title' => "Rédacteur de biographie personnelle",
            'title' => "Rédiger une biographie personnelle",
        ],
        [
            'family' => 'Brand content et messaging',
            'source_title' => "Rédacteur de la biographie de l'entreprise",
            'title' => "Rédiger une biographie d'entreprise",
        ],
        [
            'family' => 'Brand content et messaging',
            'source_title' => "Rédacteur de la vision de l'entreprise",
        ],
        [
            'family' => 'Brand content et messaging',
            'source_title' => "Rédacteur de mission d'entreprise",
        ],
        [
            'family' => 'Brand content et messaging',
            'source_title' => "Communiqué de presse",
        ],
        [
            'family' => 'Brand content et messaging',
            'source_title' => "Invitation à un événement",
        ],
        [
            'family' => 'Brand content et messaging',
            'source_title' => "Mémos internes",
        ],
        [
            'family' => 'Brand content et messaging',
            'title' => "Créer un elevator pitch de marque",
            'description' => "Condensez une marque, une offre ou une activité en pitch clair et mémorable.",
            'image' => 'microphone-2',
            'color' => '#2563EB',
            'template' => <<<'PROMPT'
Créez un elevator pitch pour : { marque | multiline | placeholder: Décrivez la marque, l'offre, l'audience et la promesse | info: Ajoutez le contexte si nécessaire. }

Le pitch doit être :
- clair
- mémorable
- concret
- facile à dire à l'oral

Proposez :
- une version courte
- une version moyenne
- une version plus premium

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Réutilisation et déclinaisons',
            'source_title' => "Contenu raccourcir",
        ],
        [
            'family' => 'Réutilisation et déclinaisons',
            'source_title' => "Extension de texte",
        ],
        [
            'family' => 'Réutilisation et déclinaisons',
            'source_title' => "Transformer un contenu en plusieurs formats",
        ],
        [
            'family' => 'Réutilisation et déclinaisons',
            'source_title' => "Traducteur",
        ],
        [
            'family' => 'Réutilisation et déclinaisons',
            'source_title' => "Adapter votre offre en différents formats publicitaires",
        ],
        [
            'family' => 'Réutilisation et déclinaisons',
            'source_title' => "Voix passive à active",
        ],
        [
            'family' => 'Réutilisation et déclinaisons',
            'title' => "Transformer un post en email",
            'description' => "Adaptez un post en e-mail prêt à envoyer.",
            'image' => 'mail-share',
            'color' => '#0F766E',
            'template' => <<<'PROMPT'
Transformez ce post en email : { contenu | multiline | placeholder: Collez le post ou décrivez son message principal | info: Ajoutez l'audience si utile. }

L'email doit :
- garder l'idée forte
- rester naturel
- inclure un objet suggéré
- se terminer par un CTA simple

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Réutilisation et déclinaisons',
            'title' => "Transformer un article en carrousel",
            'description' => "Transformez un article ou un texte long en structure de carrousel.",
            'image' => 'layout-grid',
            'color' => '#7C3AED',
            'template' => <<<'PROMPT'
Transformez ce contenu en carrousel : { contenu | multiline | placeholder: Collez l'article ou le texte à adapter | info: Ajoutez le canal si vous le connaissez. }

Retournez :
- le hook de la slide 1
- le plan slide par slide
- le CTA final

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Réutilisation et déclinaisons',
            'title' => "Transformer un webinar en série de contenus",
            'description' => "Recyclez un webinar ou une conférence en plusieurs contenus exploitables.",
            'image' => 'arrows-shuffle',
            'color' => '#EA580C',
            'template' => <<<'PROMPT'
Transformez ce webinar, live ou conférence en série de contenus : { contenu | multiline | placeholder: Résumez le webinar ou collez les notes principales | info: Ajoutez les canaux à alimenter si vous les connaissez. }

Proposez :
- 3 posts sociaux
- 1 newsletter
- 1 idée d'article
- 1 script vidéo court

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Réutilisation et déclinaisons',
            'title' => "Transformer des notes en post LinkedIn",
            'description' => "Transformez des notes brutes en post LinkedIn publiable.",
            'image' => 'notes',
            'color' => '#2563EB',
            'template' => <<<'PROMPT'
Transformez ces notes en post LinkedIn : { notes | multiline | placeholder: Collez les notes, idées ou points clés | info: Ajoutez le ton ou l'objectif si vous en avez un. }

Le post doit :
- être clair
- rester fidèle aux notes
- avoir une structure fluide
- se terminer par un CTA léger

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Réécriture et optimisation',
            'source_title' => "Améliorateur de contenu",
        ],
        [
            'family' => 'Réécriture et optimisation',
            'source_title' => "Changeur de tonalité",
        ],
        [
            'family' => 'Réécriture et optimisation',
            'source_title' => "Rédacteur de contenu",
        ],
        [
            'family' => 'Réécriture et optimisation',
            'source_title' => "Bref résumé",
        ],
        [
            'family' => 'Réécriture et optimisation',
            'source_title' => "Résumé de texte",
        ],
        [
            'family' => 'Réécriture et optimisation',
            'source_title' => "Réponses à puces",
        ],
        [
            'family' => 'Réécriture et optimisation',
            'source_title' => "Liste",
        ],
        [
            'family' => 'Réécriture et optimisation',
            'source_title' => "Trouver une accroche qui attire l'attention",
        ],
        [
            'family' => 'Réécriture et optimisation',
            'source_title' => "Trouver un titre accrocheur pour vendre",
        ],
        [
            'family' => 'Réécriture et optimisation',
            'title' => "Optimiser un CTA",
            'description' => "Améliorez un call-to-action pour le rendre plus clair et plus efficace.",
            'image' => 'cursor-click',
            'color' => '#0F766E',
            'template' => <<<'PROMPT'
Optimisez ce CTA : { cta | placeholder: Collez le CTA actuel | info: Ajoutez le contexte si nécessaire. }

Proposez :
- une version plus claire
- une version plus convaincante
- une version plus directe
- la meilleure option à retenir

Instructions supplémentaires :
- Rédigez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Performance et reporting',
            'title' => "Synthèse des performances d'un contenu",
            'description' => "Transformez des métriques brutes en lecture simple et utile.",
            'image' => 'chart-bar',
            'color' => '#2563EB',
            'template' => <<<'PROMPT'
Créez une synthèse des performances de ce contenu : { donnees | multiline | placeholder: Collez les métriques, chiffres ou observations | info: Ajoutez le contexte si nécessaire. }

Retournez :
- un résumé clair
- ce qui a bien fonctionné
- ce qui a moins bien fonctionné
- les pistes d'optimisation

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Performance et reporting',
            'title' => "Rapport éditorial hebdomadaire",
            'description' => "Créez un rapport hebdomadaire simple sur la production et la performance des contenus.",
            'image' => 'calendar-stats',
            'color' => '#0F766E',
            'template' => <<<'PROMPT'
Créez un rapport éditorial hebdomadaire à partir de : { donnees | multiline | placeholder: Collez les résultats, contenus publiés et observations de la semaine | info: Ajoutez le contexte si utile. }

Le rapport doit contenir :
- résumé de la semaine
- contenus publiés
- performances notables
- recommandations de la semaine suivante

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Performance et reporting',
            'title' => "Rapport éditorial mensuel",
            'description' => "Synthétisez un mois de contenus et de résultats.",
            'image' => 'calendar-month',
            'color' => '#7C3AED',
            'template' => <<<'PROMPT'
Créez un rapport éditorial mensuel à partir de : { donnees | multiline | placeholder: Collez les résultats et observations du mois | info: Ajoutez les objectifs si vous les connaissez. }

Le rapport doit contenir :
- synthèse du mois
- contenus marquants
- indicateurs clés
- apprentissages
- prochaines priorités

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Performance et reporting',
            'title' => "Analyser les meilleurs contenus",
            'description' => "Identifiez ce qui explique la performance des contenus les plus forts.",
            'image' => 'trophy',
            'color' => '#EA580C',
            'template' => <<<'PROMPT'
Analysez les meilleurs contenus à partir de : { donnees | multiline | placeholder: Décrivez les contenus et leurs performances | info: Ajoutez les canaux si nécessaire. }

Expliquez :
- les points communs des contenus performants
- les angles qui marchent
- les formats qui performent
- ce qu'il faut reproduire

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Performance et reporting',
            'title' => "Identifier les formats qui performent",
            'description' => "Repérez les formats de contenu les plus efficaces selon les résultats.",
            'image' => 'layout-cards',
            'color' => '#2563EB',
            'template' => <<<'PROMPT'
À partir de ces données : { donnees | multiline | placeholder: Collez les résultats par format, canal ou contenu | info: Ajoutez le contexte si utile. }

Identifiez :
- les formats les plus performants
- les formats à tester davantage
- les formats à réduire
- les prochaines priorités

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Performance et reporting',
            'title' => "Transformer des statistiques en plan d'action",
            'description' => "Passez des chiffres à des actions concrètes d'optimisation.",
            'image' => 'list-check',
            'color' => '#0F766E',
            'template' => <<<'PROMPT'
Transformez ces statistiques en plan d'action : { donnees | multiline | placeholder: Collez les métriques, résultats ou observations | info: Ajoutez l'objectif si vous le connaissez. }

Le plan d'action doit contenir :
- les constats clés
- les priorités
- les actions recommandées
- les tests à lancer

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Performance et reporting',
            'title' => "Créer des recommandations d'optimisation",
            'description' => "Proposez des améliorations concrètes à partir des résultats actuels.",
            'image' => 'sparkles',
            'color' => '#7C3AED',
            'template' => <<<'PROMPT'
Créez des recommandations d'optimisation à partir de : { contexte | multiline | placeholder: Décrivez les contenus, résultats et contraintes | info: Ajoutez les objectifs si nécessaire. }

Retournez :
- 5 à 10 recommandations concrètes
- leur impact attendu
- leur priorité

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Performance et reporting',
            'title' => "Résumer les résultats d'une campagne",
            'description' => "Transformez les résultats d'une campagne en synthèse claire pour l'équipe.",
            'image' => 'speakerphone',
            'color' => '#2563EB',
            'template' => <<<'PROMPT'
Résumez les résultats de cette campagne : { donnees | multiline | placeholder: Collez les chiffres, constats et retours utiles | info: Ajoutez l'objectif de la campagne si vous le connaissez. }

La synthèse doit contenir :
- ce qui s'est passé
- les points forts
- les points faibles
- les recommandations

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Performance et reporting',
            'title' => "Analyser les retours d'audience",
            'description' => "Faites remonter les signaux utiles à partir de commentaires, réponses et feedbacks.",
            'image' => 'messages',
            'color' => '#0F766E',
            'template' => <<<'PROMPT'
Analysez ces retours d'audience : { retours | multiline | placeholder: Collez les commentaires, réponses, messages ou verbatims | info: Ajoutez le contexte du contenu ou de la campagne. }

Retournez :
- les thèmes récurrents
- les points appréciés
- les points bloquants
- les opportunités d'amélioration

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Performance et reporting',
            'title' => "Prioriser les contenus à republier",
            'description' => "Identifiez les contenus à mettre à jour, re-diffuser ou décliner en priorité.",
            'image' => 'refresh',
            'color' => '#EA580C',
            'template' => <<<'PROMPT'
Priorisez les contenus à republier à partir de : { donnees | multiline | placeholder: Collez les contenus existants et leurs performances | info: Ajoutez les objectifs si nécessaire. }

Retournez :
- les contenus à republier en priorité
- pourquoi
- sous quelle forme les réutiliser
- le prochain plan d'action

Instructions supplémentaires :
- Répondez en { language }.
- Utilisez un ton { tone }.
PROMPT,
        ],
        [
            'family' => 'Outils spéciaux de contenu',
            'source_title' => "PromptMaster™",
        ],
        [
            'family' => 'Outils spéciaux de contenu',
            'source_title' => "Image PromptMaster™",
            'aliases' => ["PromptMaster™ Image"],
        ],
        [
            'family' => 'Outils spéciaux de contenu',
            'source_title' => "PromptMaster™ Vidéo",
        ],
        [
            'family' => 'Outils spéciaux de contenu',
            'source_title' => "Créateur d'analogies",
            'title' => "Créer des analogies",
        ],
        [
            'family' => 'Outils spéciaux de contenu',
            'source_title' => "Définition",
            'title' => "Définir un terme",
        ],
        [
            'family' => 'Outils spéciaux de contenu',
            'source_title' => "Questions",
            'aliases' => ["Réponses"],
            'title' => "Questions et réponses",
        ],
        [
            'family' => 'Outils spéciaux de contenu',
            'source_title' => "Expliquez à l'enfant",
            'title' => "Expliquer simplement",
        ],
        [
            'family' => 'Outils spéciaux de contenu',
            'source_title' => "Présentez un journaliste",
            'title' => "Pitch journaliste",
        ],
        [
            'family' => 'Outils spéciaux de contenu',
            'source_title' => "Notifications par application et SMS",
        ],
        [
            'family' => 'Outils spéciaux de contenu',
            'source_title' => "Guide Étape par Étape",
        ],
    ],
];
