import { extendedGuides } from "./content-extended";

export type CalloutKind = "info" | "success" | "warning" | "danger" | "neutral";

export type Block =
  | { type: "paragraph"; text: string }
  | { type: "list"; items: string[]; ordered?: boolean }
  | { type: "cards"; items: { title: string; text: string; accent?: CalloutKind }[] }
  | { type: "callout"; kind: CalloutKind; title: string; text: string }
  | { type: "steps"; items: { title: string; text: string }[] }
  | { type: "table"; headers: string[]; rows: string[][] }
  | { type: "code"; label?: string; code: string }
  | { type: "stats"; items: { label: string; value: string; detail: string }[] }
  | { type: "tags"; items: string[] };

export type GuideSection = {
  title: string;
  blocks: Block[];
};

export type Guide = {
  slug: string;
  group: string;
  number: string;
  title: string;
  lead: string;
  readingTime: string;
  keywords: string[];
  sections: GuideSection[];
};

export const groupMeta = [
  { id: "decouvrir", label: "I · Découvrir", mark: "01" },
  { id: "creer", label: "II · Créer avec l’IA", mark: "02" },
  { id: "collaborer", label: "III · Organiser & collaborer", mark: "03" },
  { id: "administrer", label: "IV · Administrer", mark: "04" },
  { id: "exploiter", label: "V · Installer & exploiter", mark: "05" },
  { id: "developper", label: "VI · Développer", mark: "06" },
];

const baseGuides: Guide[] = [
  {
    slug: "introduction",
    group: "decouvrir",
    number: "01",
    title: "Introduction à Avatawork",
    lead: "Comprendre la plateforme, ses principes et la manière dont elle rassemble production, connaissances et collaboration assistées par l’IA.",
    readingTime: "6 min",
    keywords: ["présentation", "plateforme", "saas", "ia", "multimodal", "self-hosted"],
    sections: [
      {
        title: "Une plateforme de travail, pas une collection de générateurs",
        blocks: [
          { type: "paragraph", text: "Avatawork est une plateforme de production assistée par IA, multi-espace de travail et auto-hébergeable. Elle relie les conversations, les documents, les médias, les sources de connaissance, les dossiers projet et les outils de collaboration dans une même continuité de travail." },
          { type: "cards", items: [
            { title: "Produire", text: "Créer, réécrire, coder, transcrire, générer des images, des vidéos et des voix avec le modèle approprié.", accent: "neutral" },
            { title: "Capitaliser", text: "Transformer fichiers, liens, conversations et livrables en connaissances retrouvables et réutilisables.", accent: "info" },
            { title: "Organiser", text: "Rassembler tâches, contacts, liens, livrables et contexte dans des Dossiers Client ou Projet.", accent: "success" },
            { title: "Collaborer", text: "Partager avec des rôles explicites, commenter, présenter au client et préserver l’isolation de chaque espace.", accent: "warning" },
          ] },
        ],
      },
      {
        title: "Ce qui distingue Avatawork",
        blocks: [
          { type: "stats", items: [
            { label: "Version documentée", value: "4.1.1", detail: "État du produit au 22 juillet 2026" },
            { label: "Architecture", value: "Hybride", detail: "PHP/Twig, Alpine, React et Tiptap" },
            { label: "Isolation", value: "Workspace", detail: "Données et droits séparés par espace" },
            { label: "Modèles", value: "Multi-provider", detail: "Cloud, compatibles OpenAI et local" },
          ] },
          { type: "list", items: [
            "Chat temporaire non conservé dans l’historique pour les échanges sensibles.",
            "Raisonnement configurable par message lorsque le modèle le prend en charge.",
            "Editor avec collaboration, commentaires, historique et chat contextuel intégré.",
            "Visual Studio pour composer des workflows multimodaux sur un canvas.",
            "Dossiers de travail avec tâches, liens, personnes et mémoire métier.",
            "Deux modes d’usage : comptage continu des crédits ou facturation par session.",
          ] },
          { type: "callout", kind: "info", title: "Documentation officielle", text: "Ce site décrit exclusivement Avatawork 4.1.1. Les parcours, capacités et recommandations présentés ici sont vérifiés contre le produit, ses contrats et ses guides techniques." },
        ],
      },
      {
        title: "À qui s’adresse cette documentation ?",
        blocks: [
          { type: "table", headers: ["Profil", "Parcours conseillé", "Objectif"], rows: [
            ["Utilisateur", "Prise en main → Chat → Dossiers → Editor", "Produire et retrouver son travail"],
            ["Responsable d’espace", "Workspaces → Partage → Facturation", "Organiser une équipe et ses usages"],
            ["Administrateur", "Configuration → Modèles → Sécurité → Exploitation", "Opérer une instance fiable"],
            ["Développeur", "Architecture → API → Extensions", "Intégrer ou faire évoluer Avatawork"],
          ] },
        ],
      },
    ],
  },
  {
    slug: "prise-en-main",
    group: "decouvrir",
    number: "02",
    title: "Prise en main",
    lead: "Le parcours le plus court pour passer d’un compte neuf à un premier travail utile, correctement rangé et partageable.",
    readingTime: "16 min",
    keywords: ["démarrage", "première connexion", "workspace", "premier chat", "onboarding"],
    sections: [
      {
        title: "Votre premier quart d’heure",
        blocks: [
          { type: "steps", items: [
            { title: "Choisir l’espace actif", text: "Ouvrez le sélecteur d’espaces et vérifiez l’organisation dans laquelle le travail doit être créé." },
            { title: "Vérifier le modèle", text: "Dans le Chat, choisissez un modèle disponible. Si votre organisation utilise BYOK, ajoutez d’abord la clé fournisseur autorisée." },
            { title: "Lancer une conversation", text: "Posez une demande concrète, joignez si nécessaire un fichier et activez le raisonnement uniquement pour les tâches qui en bénéficient." },
            { title: "Créer un Dossier", text: "Créez un Dossier Client ou Projet, ajoutez son contexte, puis rattachez-y la conversation ou le livrable." },
            { title: "Transformer le résultat", text: "Poursuivez dans Editor, Presenter ou Visual Studio selon le type de livrable attendu." },
          ] },
        ],
      },
      {
        title: "Repères de navigation",
        blocks: [
          { type: "cards", items: [
            { title: "Accueil", text: "Vue rapide sur vos espaces de travail, Dossiers et actions fréquentes." },
            { title: "Bibliothèque", text: "Conversations, documents, images, vidéos, audio, code, transcriptions et autres productions." },
            { title: "Création", text: "Outils spécialisés pour écrire, coder, classer, transcrire et produire des médias." },
            { title: "Applications", text: "Chat, PromptKit, Studio, Editor, Visual Studio et autres surfaces activées." },
          ] },
          { type: "callout", kind: "warning", title: "Toujours vérifier l’espace actif", text: "L’espace détermine les crédits, les modèles, les clés BYOK, les membres et les droits. Une ressource créée dans le mauvais espace ne doit pas être déplacée sans contrôler l’impact du partage." },
        ],
      },
      {
        title: "Bon réflexe de départ",
        blocks: [
          { type: "list", items: [
            "Nommer les conversations et documents avec une intention claire.",
            "Créer le Dossier avant d’accumuler des ressources dispersées.",
            "Utiliser une Source pour les connaissances durables, une pièce jointe pour le contexte ponctuel.",
            "Choisir le modèle selon la tâche et non selon sa seule puissance supposée.",
            "Contrôler les crédits estimés avant une génération image, vidéo ou audio coûteuse.",
          ] },
        ],
      },
    ],
  },
  {
    slug: "concepts-cles",
    group: "decouvrir",
    number: "03",
    title: "Concepts clés",
    lead: "Le vocabulaire commun d’Avatawork : espaces, ressources, contexte, crédits, modèles et publication.",
    readingTime: "7 min",
    keywords: ["glossaire", "workspace", "source", "assistant", "preset", "crédits", "publication"],
    sections: [
      {
        title: "Les objets structurants",
        blocks: [
          { type: "table", headers: ["Objet", "Rôle", "Exemple"], rows: [
            ["Espace de travail", "Frontière d’organisation, de droits et de facturation", "Agence, équipe ou client"],
            ["Ressource", "Contenu créé ou importé", "Conversation, document, image, Canvas"],
            ["Source", "Connaissance durable interrogeable", "PDF, procédure, URL"],
            ["Assistant", "Comportement IA configuré avec sources et règles", "Assistant juridique interne"],
            ["PromptKit", "Modèle de demande réutilisable", "Brief de campagne"],
            ["Dossier", "Conteneur métier et contexte projet", "Client X / Refonte du site"],
            ["Crédit", "Unité commune de consommation", "Texte, image, audio ou vidéo"],
          ] },
        ],
      },
      {
        title: "Ressource interne et publication externe",
        blocks: [
          { type: "paragraph", text: "La visibilité interne et la publication sont deux dimensions différentes. Une ressource peut être privée ou partagée dans un espace sans être publique. Une présentation ou une projection peut disposer d’un lien public sans accorder de rôle interne à son visiteur." },
          { type: "callout", kind: "danger", title: "Un lien public n’est pas un droit interne", text: "Les routes publiques, secrets de partage et mots de passe de présentation ne remplacent jamais les rôles Avatawork. Ils donnent accès uniquement à la projection explicitement publiée." },
        ],
      },
      {
        title: "Contexte et mémoire",
        blocks: [
          { type: "cards", items: [
            { title: "Contexte ponctuel", text: "Pièce jointe, sélection de texte ou instruction valable pour l’échange courant.", accent: "neutral" },
            { title: "Contexte de Dossier", text: "Informations, liens, tâches et ressources associées à un projet ou un client.", accent: "info" },
            { title: "Source", text: "Contenu indexé et réutilisable par les assistants autorisés.", accent: "success" },
            { title: "Mémoire", text: "Préférence ou connaissance durable enregistrée avec une portée contrôlée.", accent: "warning" },
          ] },
        ],
      },
    ],
  },
  {
    slug: "chat",
    group: "creer",
    number: "04",
    title: "Chat et conversations",
    lead: "Dialoguer avec les modèles, contrôler le raisonnement, citer les sources et préserver la confidentialité d’un échange.",
    readingTime: "10 min",
    keywords: ["chat", "conversation", "incognito", "temporaire", "raisonnement", "thinking", "sources", "streaming"],
    sections: [
      {
        title: "Composer une demande",
        blocks: [
          { type: "steps", items: [
            { title: "Choisir le modèle", text: "Sélectionnez un modèle disponible pour la capacité attendue. Les modèles visibles dépendent de l’administration, du plan et des clés configurées." },
            { title: "Définir le contexte", text: "Joignez un fichier, liez un Dossier ou utilisez un Assistant lorsque la réponse doit s’appuyer sur des connaissances précises." },
            { title: "Régler le raisonnement", text: "Activez la réflexion et choisissez l’effort seulement sur les modèles compatibles. Le réglage est propre au message." },
            { title: "Envoyer et suivre le flux", text: "La réponse apparaît progressivement. Les erreurs et citations sont rendues comme des parties distinctes du message." },
          ] },
          { type: "callout", kind: "info", title: "Le raisonnement peut être désactivé", text: "Sur les modèles OpenAI-compatibles personnalisés, l’état désactivé est transmis explicitement. Un modèle non compatible ne doit pas afficher de faux niveau d’effort." },
        ],
      },
      {
        title: "Chats temporaires",
        blocks: [
          { type: "paragraph", text: "Le mode temporaire crée une conversation qui n’est pas ajoutée à l’historique. Il convient aux demandes ponctuelles ou sensibles qui ne doivent pas devenir une ressource durable de la Bibliothèque." },
          { type: "list", items: [
            "Vérifier l’indicateur temporaire avant d’envoyer le premier message.",
            "Ne pas confondre absence d’historique et absence de traitement par le fournisseur IA.",
            "Éviter de joindre des données interdites par la politique de votre organisation.",
            "Exporter manuellement un résultat utile avant de fermer si vous souhaitez le conserver.",
          ] },
          { type: "callout", kind: "warning", title: "Confidentialité en couches", text: "Le mode temporaire limite la conservation dans Avatawork. Les politiques de rétention du fournisseur, les journaux techniques et les sauvegardes restent régis par la configuration de l’instance." },
        ],
      },
      {
        title: "Parties de message, sources et erreurs",
        blocks: [
          { type: "cards", items: [
            { title: "Texte", text: "Contenu principal diffusé pendant le streaming." },
            { title: "Sources", text: "Citations repliables avec provenance quand un outil ou une recherche fournit des références.", accent: "success" },
            { title: "Erreur", text: "Callout lisible intégré au message, sans confondre l’échec avec une réponse du modèle.", accent: "danger" },
            { title: "Outil ou média", text: "Résultat structuré, fichier, image, audio ou autre partie spécialisée.", accent: "info" },
          ] },
          { type: "paragraph", text: "Cette architecture par parties permet d’étendre le Chat sans réinterpréter un bloc de texte monolithique. Elle prépare notamment les outils, Skills et connecteurs futurs." },
        ],
      },
      {
        title: "Usage quotidien",
        blocks: [
          { type: "list", items: [
            "Épingler ou renommer une conversation importante.",
            "Régénérer une réponse seulement après avoir corrigé l’instruction ou le contexte.",
            "Vérifier les citations avant d’utiliser une information sensible.",
            "Utiliser l’audio uniquement après une action volontaire ; le navigateur n’initialise pas le microphone automatiquement.",
            "Surveiller l’indicateur de limite quotidienne ou de session affiché près du compositeur.",
          ] },
        ],
      },
    ],
  },
  {
    slug: "studio-creation",
    group: "creer",
    number: "05",
    title: "Outils de création",
    lead: "Choisir la bonne surface pour écrire, composer, coder, classer ou transformer un contenu.",
    readingTime: "9 min",
    keywords: ["writer", "composer", "coder", "classifier", "création", "texte", "code"],
    sections: [
      {
        title: "Quel outil utiliser ?",
        blocks: [
          { type: "table", headers: ["Outil", "Usage principal", "Sortie"], rows: [
            ["Writer", "Production guidée à partir d’un formulaire", "Texte ou document structuré"],
            ["Composer", "Création libre avec options de modèle", "Contenu long ou multimodal"],
            ["Coder", "Génération et explication de code", "Code avec mise en forme"],
            ["Classifier", "Catégorisation d’un contenu selon une taxonomie", "Classe, score ou structure"],
            ["PromptKit", "Exécution d’un prompt réutilisable", "Sortie standardisée"],
            ["Editor", "Révision et enrichissement d’un document", "Document collaboratif"],
          ] },
        ],
      },
      {
        title: "Modèles de sortie",
        blocks: [
          { type: "paragraph", text: "Un preset peut définir un contrat de sortie : texte libre, HTML, document, tableur, présentation ou structure métier. Le modèle est responsable du contenu ; Avatawork valide et rend la forme attendue." },
          { type: "tags", items: ["Texte", "Markdown", "HTML", "JSON", "DOCX", "XLSX", "PPTX", "PDF"] },
          { type: "callout", kind: "warning", title: "Toujours relire la sortie", text: "Une structure valide n’est pas une preuve d’exactitude. Contrôlez les chiffres, les noms, les sources et les obligations avant diffusion." },
        ],
      },
      {
        title: "Choix du modèle",
        blocks: [
          { type: "cards", items: [
            { title: "Rapide", text: "Reformulation, extraction, classification et tâches répétitives." },
            { title: "Raisonnement", text: "Planification, arbitrage, analyse complexe et code difficile.", accent: "info" },
            { title: "Long contexte", text: "Documents volumineux et synthèse multi-source.", accent: "success" },
            { title: "Multimodal", text: "Compréhension combinée de texte, image, audio ou vidéo.", accent: "warning" },
          ] },
        ],
      },
    ],
  },
  {
    slug: "media",
    group: "creer",
    number: "06",
    title: "Image, vidéo et audio",
    lead: "Générer et transformer des médias avec les workflows adaptés, tout en maîtrisant références, coûts et délais asynchrones.",
    readingTime: "10 min",
    keywords: ["image", "video", "audio", "fal", "luma", "elevenlabs", "voix", "transcription"],
    sections: [
      {
        title: "Studio Image et Vidéo",
        blocks: [
          { type: "cards", items: [
            { title: "Créer", text: "Génération à partir d’une invite, d’une image ou de frames." },
            { title: "Référence", text: "Préserver un style, un sujet ou une continuité visuelle grâce aux références.", accent: "info" },
            { title: "Modifier", text: "Transformer un média existant avec une instruction ciblée.", accent: "success" },
            { title: "Améliorer", text: "Augmenter la qualité, la netteté ou la résolution selon le modèle.", accent: "warning" },
          ] },
          { type: "paragraph", text: "Les workflows vidéo peuvent utiliser des tags de référence fal.ai afin d’associer clairement les médias d’entrée à l’instruction. Les jobs longs sont suivis jusqu’à leur réussite, leur échec ou leur expiration." },
        ],
      },
      {
        title: "Voix et transcription",
        blocks: [
          { type: "table", headers: ["Surface", "Fonction", "Points d’attention"], rows: [
            ["Voiceover", "Transformer un texte en voix", "Langue, voix, débit, crédits"],
            ["Transcriber", "Convertir un audio/vidéo en texte", "Durée, langue, segmentation"],
            ["Voice Isolator", "Séparer la voix du bruit", "Qualité de l’original"],
            ["Voices", "Gérer les voix disponibles", "Droits et fournisseur"],
            ["Lip sync", "Synchroniser une voix et un visage", "Consentement, durée, format"],
          ] },
        ],
      },
      {
        title: "Bonnes pratiques média",
        blocks: [
          { type: "list", items: [
            "Vérifier l’estimation de crédits avant le lancement.",
            "Utiliser un format et une résolution adaptés au canal final.",
            "Conserver les références autorisées dans un Dossier ou la Bibliothèque.",
            "Ne pas relancer un job asynchrone simplement parce que l’interface attend encore.",
            "Respecter le droit à l’image, les droits de voix et les licences des médias fournis.",
          ] },
          { type: "callout", kind: "danger", title: "Consentement obligatoire", text: "Le clonage de voix, le face swap et le lip sync ne doivent être utilisés qu’avec les droits et consentements nécessaires. La disponibilité technique d’un modèle ne constitue pas une autorisation juridique." },
        ],
      },
    ],
  },
  {
    slug: "sources-assistants",
    group: "creer",
    number: "07",
    title: "Sources et Assistants",
    lead: "Construire une base de connaissance contrôlée et la mettre au service d’assistants spécialisés.",
    readingTime: "9 min",
    keywords: ["source", "assistant", "rag", "fichier", "lien", "dataset", "connaissance"],
    sections: [
      {
        title: "Sources de connaissance",
        blocks: [
          { type: "paragraph", text: "Une Source représente une connaissance durable que l’IA peut retrouver. Elle peut provenir d’un fichier ou d’un lien. Avatawork extrait le contenu, prépare les fragments et les indexe avec la portée d’accès de la ressource." },
          { type: "tags", items: ["PDF", "Word", "HTML", "XML", "JSON", "YAML", "CSV", "Texte", "Lien web"] },
          { type: "steps", items: [
            { title: "Ajouter", text: "Importez un fichier autorisé ou saisissez une URL accessible." },
            { title: "Qualifier", text: "Donnez un nom clair, une description et la bonne portée d’accès." },
            { title: "Attendre l’indexation", text: "L’état doit être prêt avant utilisation dans un Assistant." },
            { title: "Tester", text: "Posez une question factuelle et vérifiez que la citation correspond au contenu source." },
          ] },
        ],
      },
      {
        title: "Assistants spécialisés",
        blocks: [
          { type: "cards", items: [
            { title: "Instructions", text: "Rôle, ton, limites et méthode de réponse de l’assistant." },
            { title: "Modèle", text: "Fournisseur et modèle utilisés lorsque l’assistant répond.", accent: "info" },
            { title: "Données", text: "Sources et unités de connaissance autorisées.", accent: "success" },
            { title: "Presets", text: "Prompts ou actions guidées proposés à l’utilisateur.", accent: "warning" },
          ] },
          { type: "callout", kind: "info", title: "Injection d’instructions", text: "Les instructions d’un assistant OpenAI ou xAI sont injectées dans la requête de manière contrôlée. Testez toujours le comportement réel du modèle après modification." },
        ],
      },
      {
        title: "Qualité du RAG",
        blocks: [
          { type: "list", items: [
            "Préférer des sources courtes, datées et bien structurées à un dépôt massif non gouverné.",
            "Supprimer les doublons et versions obsolètes.",
            "Ne jamais partager une Source pour contourner les droits d’un Dossier parent.",
            "Contrôler les citations : l’assistant peut synthétiser mais ne doit pas inventer la provenance.",
            "Réindexer après une modification substantielle du contenu.",
          ] },
        ],
      },
    ],
  },
  {
    slug: "promptkit",
    group: "creer",
    number: "08",
    title: "PromptKit et modèles de prompts",
    lead: "Transformer un bon prompt en outil réutilisable, guidé et cohérent pour toute une équipe.",
    readingTime: "8 min",
    keywords: ["promptkit", "preset", "template", "prompt", "variables", "sortie"],
    sections: [
      {
        title: "Anatomie d’un PromptKit",
        blocks: [
          { type: "table", headers: ["Élément", "Fonction"], rows: [
            ["Titre et description", "Rendent l’usage compréhensible sans lire le prompt"],
            ["Champs d’entrée", "Collectent le contexte de manière structurée"],
            ["Template", "Assemble instructions, variables et règles"],
            ["Modèle conseillé", "Oriente vers une capacité adaptée"],
            ["Contrat de sortie", "Fixe la forme du résultat attendu"],
            ["Visibilité", "Détermine qui peut le découvrir et l’utiliser"],
          ] },
        ],
      },
      {
        title: "Syntaxe des champs",
        blocks: [
          { type: "paragraph", text: "Un champ s’écrit entre accolades. Le premier élément est un nom court en snake_case ; les éléments suivants sont des filtres séparés par |. Avatawork transforme ces déclarations en contrôles de formulaire." },
          { type: "code", label: "Champs texte", code: "{ sujet | label:Sujet | placeholder:Quel sujet traiter ? }\n{ brief | multiline | label:Brief | placeholder:Décrivez le contexte }\n{ contraintes | multiline | optional | label:Contraintes }" },
          { type: "table", headers: ["Filtre", "Effet"], rows: [
            ["label:...", "Libellé visible du champ"],
            ["info:...", "Texte d’aide"],
            ["placeholder:...", "Exemple affiché dans une entrée texte"],
            ["value:...", "Valeur initiale"],
            ["optional", "Champ non obligatoire"],
            ["multiline", "Zone de texte sur plusieurs lignes"],
          ] },
          { type: "callout", kind: "warning", title: "Échapper et valider les entrées", text: "Une variable utilisateur n’est jamais une instruction de confiance. Le template doit séparer clairement données, règles et format de sortie." },
        ],
      },
      {
        title: "Listes et tableaux répétables",
        blocks: [
          { type: "code", label: "Liste de choix", code: "{ audience | type:enum | label:Audience | options:Grand public,Fondateurs,Experts }" },
          { type: "code", label: "Lignes répétables", code: "{ lignes | type:table | label:Lignes | columns:description=Description;quantity=Quantité;unit_price=Prix unitaire }" },
          { type: "paragraph", text: "type:enum produit une sélection à partir des valeurs séparées par des virgules. type:table produit des lignes répétables ; les colonnes sont séparées par des points-virgules et chaque libellé suit nom=Libellé." },
          { type: "callout", kind: "info", title: "Garder peu de colonnes", text: "Le tableau convient aux lignes de facture, clauses, participants ou entrées répétées. Pour un simple contexte libre, un champ multiline reste plus lisible." },
        ],
      },
      {
        title: "Champs intégrés",
        blocks: [
          { type: "table", headers: ["Champ", "Comportement"], rows: [
            ["{ language }", "Sélection de langue construite depuis les locales disponibles"],
            ["{ tone }", "Sélection de ton fournie par Avatawork"],
            ["{ programming_language }", "Langage de programmation, avec entrée adaptée"],
          ] },
          { type: "paragraph", text: "N’ajoutez ces champs que si l’utilisateur doit réellement choisir la langue, le ton ou le langage à chaque exécution. Une valeur fixe et métier doit rester dans l’instruction." },
        ],
      },
      {
        title: "Exemple complet",
        blocks: [
          { type: "code", label: "Prompt prêt à utiliser", code: "Tu es consultant en stratégie.\n\nAnalyse le brief suivant :\n{ brief | multiline | label:Brief | placeholder:Contexte, objectifs et situation actuelle }\n\nAudience : { audience | type:enum | label:Audience | options:Direction,Équipe opérationnelle,Client }\nContraintes facultatives : { contraintes | multiline | optional | label:Contraintes }\nLangue de réponse : { language }\nTon : { tone }\n\nRetourne :\n1. une synthèse factuelle ;\n2. les trois priorités ;\n3. un plan d’action avec responsable, échéance et indicateur.\nN’invente aucune donnée absente du brief." },
          { type: "callout", kind: "danger", title: "Pas de pseudo-Twig dans le prompt", text: "Les conditions {% if %}, boucles et schémas JSON intégrés au template ne font pas partie de la syntaxe PromptKit prise en charge. Écrivez une instruction qui reste valide lorsque le champ optionnel est vide." },
        ],
      },
      {
        title: "Contrats de sortie",
        blocks: [
          { type: "paragraph", text: "Un PromptKit peut proposer des modèles de sortie pour transformer le résultat en document HTML, Word, Excel ou PowerPoint selon les capacités activées. Les placeholders de sortie sont distincts des champs du prompt." },
          { type: "list", items: [
            "Utiliser des placeholders scalaires comme ${client_name} pour une valeur unique.",
            "Dans Word ou Excel, garder un token entier dans le même run ou la même cellule.",
            "Placer les champs répétables d’un tableau sur une seule ligne modèle.",
            "PowerPoint V1 prend en charge les placeholders simples ; éviter les structures répétées complexes.",
            "Prévisualiser le fichier produit avec des valeurs longues, vides et accentuées.",
          ] },
        ],
      },
      {
        title: "Cycle de vie",
        blocks: [
          { type: "steps", items: [
            { title: "Prototyper", text: "Tester le prompt sur plusieurs cas réels dans un espace privé." },
            { title: "Standardiser", text: "Créer les champs, les valeurs par défaut et le contrat de sortie." },
            { title: "Partager", text: "Attribuer le rôle approprié à l’espace ou à des membres." },
            { title: "Mesurer", text: "Observer la qualité, les erreurs et le coût d’exécution." },
            { title: "Versionner", text: "Modifier avec prudence lorsqu’un modèle est utilisé dans des processus métier." },
          ] },
        ],
      },
      {
        title: "Checklist avant partage",
        blocks: [
          { type: "list", items: [
            "Entre deux et six champs réellement réutilisables, avec libellés compréhensibles.",
            "Aucun secret ou donnée client placé dans une valeur par défaut.",
            "Instruction, données et format de sortie clairement séparés.",
            "Tests sur cas nominal, champ vide, texte long et contenu hostile.",
            "Modèle, coût, visibilité et droits de l’espace vérifiés.",
            "Versionner prudemment un template déjà utilisé dans un processus métier.",
          ] },
        ],
      },
    ],
  },
  {
    slug: "editor-presenter",
    group: "creer",
    number: "09",
    title: "Editor et Presenter",
    lead: "Rédiger un document structuré, collaborer avec l’IA et le transformer en expérience de présentation client.",
    readingTime: "10 min",
    keywords: ["editor", "document", "présentation", "presenter", "commentaire", "révision", "collaboration"],
    sections: [
      {
        title: "Editor",
        blocks: [
          { type: "paragraph", text: "Editor est une surface de document structurée. Le contenu est composé de blocs éditables, avec historique, commentaires, présence et actions IA limitées au document ou à la sélection active." },
          { type: "cards", items: [
            { title: "Chat contextuel", text: "Le panneau visible se charge dès l’ouverture du document et peut répondre à partir de son contenu.", accent: "info" },
            { title: "Actions de sélection", text: "Améliorer, raccourcir, développer, corriger, simplifier, traduire ou poursuivre.", accent: "success" },
            { title: "Révisions", text: "Consulter l’historique sans bloquer le chargement initial du document." },
            { title: "Commentaires", text: "Discuter d’un passage et conserver le contexte de revue.", accent: "warning" },
          ] },
        ],
      },
      {
        title: "Collaboration fiable",
        blocks: [
          { type: "list", items: [
            "Le document reste utilisable pendant le chargement du chat.",
            "Présence et collaboration se suspendent lorsque l’onglet est masqué.",
            "Une requête de conversation en cours est dédupliquée si le panneau IA est ouvert à nouveau.",
            "En cas d’échec, le chat propose de réessayer sans bloquer l’éditeur.",
            "Les panneaux lourds — historique, commentaires et IA — sont chargés à la première ouverture utile.",
          ] },
        ],
      },
      {
        title: "Presenter et revue client",
        blocks: [
          { type: "paragraph", text: "Presenter transforme des contenus en présentation partageable. Les destinataires, commentaires, états de revue, secrets et mots de passe éventuels sont gérés séparément des droits internes Avatawork." },
          { type: "steps", items: [
            { title: "Composer", text: "Ajoutez les sections, médias et pièces jointes utiles à la revue." },
            { title: "Prévisualiser", text: "Contrôlez le rendu public et retirez toute information interne." },
            { title: "Protéger", text: "Activez si nécessaire mot de passe ou secret de partage." },
            { title: "Inviter", text: "Ajoutez les destinataires et définissez le parcours de retour." },
            { title: "Clore", text: "Archivez ou désactivez le partage lorsque la revue est terminée." },
          ] },
        ],
      },
    ],
  },
  {
    slug: "visual-studio",
    group: "creer",
    number: "10",
    title: "Visual Studio",
    lead: "Composer sur un canvas des workflows visuels et multimodaux sans perdre le lien avec les Dossiers et la Bibliothèque.",
    readingTime: "9 min",
    keywords: ["visual studio", "canvas", "nodes", "workflow", "xyflow", "graphe"],
    sections: [
      {
        title: "Le modèle mental du Canvas",
        blocks: [
          { type: "cards", items: [
            { title: "Nœud", text: "Une entrée, une transformation, un modèle ou une sortie." },
            { title: "Connexion", text: "Le passage d’une donnée compatible entre deux nœuds.", accent: "info" },
            { title: "Projet", text: "Le graphe, ses paramètres, ses métadonnées et son état de sauvegarde.", accent: "success" },
            { title: "Exécution", text: "La résolution des nœuds nécessaires selon leurs dépendances.", accent: "warning" },
          ] },
        ],
      },
      {
        title: "Créer un projet",
        blocks: [
          { type: "steps", items: [
            { title: "Partir vide ou d’un modèle", text: "Choisissez un template seulement s’il correspond réellement au résultat attendu." },
            { title: "Ajouter les entrées", text: "Texte, fichiers, médias ou références de Dossier." },
            { title: "Relier les nœuds", text: "Vérifiez la compatibilité des types et les paramètres de chaque modèle." },
            { title: "Tester par étapes", text: "Exécutez les branches critiques avant le workflow complet." },
            { title: "Nommer et rattacher", text: "Le projet Untitled n’est créé qu’au premier changement ou enregistrement ; associez-le ensuite au bon Dossier." },
          ] },
        ],
      },
      {
        title: "Performance et reprise",
        blocks: [
          { type: "list", items: [
            "Seuls les nœuds visibles sont rendus en priorité sur les grands graphes.",
            "Les panneaux de templates, médias, partage, export, QA et journaux sont chargés à l’ouverture.",
            "Une erreur de panneau ne doit pas rendre le canvas inutilisable.",
            "Les longues listes utilisent la virtualisation pour limiter le travail du navigateur.",
            "En cas d’échec fournisseur, corrigez le nœud fautif avant de relancer tout le graphe.",
          ] },
        ],
      },
    ],
  },
  {
    slug: "veille-coach",
    group: "creer",
    number: "11",
    title: "Veille, Coach et publications",
    lead: "Faire d’Avatawork un système d’apprentissage continu : surveiller, progresser et diffuser les résultats utiles.",
    readingTime: "8 min",
    keywords: ["veille", "watch", "coach", "progression", "publication", "monitor"],
    sections: [
      {
        title: "Veille",
        blocks: [
          { type: "paragraph", text: "La Veille combine sources web, moniteurs, extraction et synthèse. Elle sert à suivre des sujets définis sans confondre découverte automatique et validation éditoriale." },
          { type: "list", items: [
            "Définir une question de veille et des critères de pertinence.",
            "Choisir les domaines ou sources de confiance.",
            "Planifier une fréquence cohérente avec la volatilité du sujet.",
            "Valider les éléments avant de les transformer en mémoire, Source ou publication.",
          ] },
        ],
      },
      {
        title: "Coach et progression",
        blocks: [
          { type: "paragraph", text: "Le module de progression structure objectifs, activités, mémoires, feedback et niveaux de maîtrise. Ces éléments peuvent enrichir un accompagnement IA sous réserve des droits de l’utilisateur et de l’espace." },
          { type: "callout", kind: "info", title: "Mémoire explicite", text: "Une information utile à long terme doit être enregistrée avec une portée claire. Ne transformez pas automatiquement toute conversation en mémoire." },
        ],
      },
      {
        title: "Publications",
        blocks: [
          { type: "paragraph", text: "Les capacités de publication gèrent sites, contenus, abonnés, envois et destinataires. Elles sont distinctes des partages internes et doivent disposer de leur propre validation éditoriale et juridique." },
          { type: "callout", kind: "warning", title: "Publication = exposition", text: "Avant diffusion, vérifiez droits d’auteur, consentements, données personnelles, liens, tracking et mécanisme de désabonnement applicable." },
        ],
      },
    ],
  },
  {
    slug: "dossiers",
    group: "collaborer",
    number: "12",
    title: "Dossiers de travail",
    lead: "Rassembler dans un même espace métier les personnes, tâches, liens, contenus et productions liés à un client ou un projet.",
    readingTime: "10 min",
    keywords: ["work folder", "dossier", "client", "projet", "tâche", "contact", "contexte"],
    sections: [
      {
        title: "Dossier Client ou Projet",
        blocks: [
          { type: "table", headers: ["Élément", "Usage"], rows: [
            ["Contexte", "Résumé stable, objectifs, contraintes et informations utiles à l’IA"],
            ["Tâches", "Travail ouvert, responsable, priorité et état"],
            ["Personnes", "Contacts et rôles liés au client ou au projet"],
            ["Liens", "Références web ou ressources Avatawork"],
            ["Éléments", "Notes et objets structurés propres au dossier"],
            ["Ressources liées", "Conversations, documents, présentations et Canvas"],
            ["Enfants", "Sous-dossiers et compteur de tâches ouvertes"],
          ] },
        ],
      },
      {
        title: "Structurer sans surcharger",
        blocks: [
          { type: "steps", items: [
            { title: "Nommer par intention", text: "Utilisez un nom compréhensible hors contexte, pas seulement le nom du client." },
            { title: "Écrire le résumé", text: "Donnez à l’équipe et à l’IA une base stable en quelques paragraphes." },
            { title: "Créer les tâches actives", text: "Ne copiez pas un backlog complet si seules quelques actions sont réellement ouvertes." },
            { title: "Lier plutôt que dupliquer", text: "Une ressource garde son propriétaire et ses droits ; un lien ne crée pas une seconde copie." },
            { title: "Réviser périodiquement", text: "Fermez les tâches, retirez les liens obsolètes et actualisez le contexte." },
          ] },
        ],
      },
      {
        title: "Chargement et synchronisation",
        blocks: [
          { type: "paragraph", text: "Le premier écran utilise une vue agrégée et limitée. Les listes complètes se chargent à l’ouverture de leur onglet ou avec « Voir plus ». Après une mutation, seule la collection concernée est actualisée." },
          { type: "callout", kind: "success", title: "Navigation sans réponse périmée", text: "Lors d’un changement rapide de Dossier, l’appel précédent est annulé. Une ancienne réponse ne doit jamais remplacer l’état du Dossier actif." },
        ],
      },
    ],
  },
  {
    slug: "bibliotheque",
    group: "collaborer",
    number: "13",
    title: "Bibliothèque",
    lead: "Retrouver les productions générées ou importées, les organiser et les réutiliser sans créer de doublons inutiles.",
    readingTime: "7 min",
    keywords: ["library", "bibliothèque", "conversation", "document", "image", "video", "audio"],
    sections: [
      {
        title: "Types de contenus",
        blocks: [
          { type: "tags", items: ["Conversations", "Documents", "Code", "Compositions", "Images", "Vidéos", "Voix", "Audio", "Transcriptions", "Classifications", "Mémoires"] },
          { type: "paragraph", text: "Chaque entrée possède un type, des métadonnées, une portée d’accès et parfois un fichier physique. Une ressource peut être rattachée à un Dossier sans être dupliquée." },
        ],
      },
      {
        title: "Retrouver et gérer",
        blocks: [
          { type: "list", items: [
            "Rechercher par titre et utiliser les filtres de type.",
            "Épingler les ressources fréquemment utilisées.",
            "Ouvrir le menu d’une ligne pour renommer, lier, partager ou supprimer selon vos droits.",
            "La suppression place les ressources compatibles dans une corbeille avant purge.",
            "Vérifier le Dossier et le propriétaire avant de transférer ou publier.",
          ] },
        ],
      },
      {
        title: "Contenu historique",
        blocks: [
          { type: "callout", kind: "info", title: "Compatibilité des anciens messages", text: "Les outils comme ChatHistory savent encore lire l’ancien contenu monolithique. Les nouvelles conversations utilisent des parties de message structurées." },
        ],
      },
    ],
  },
  {
    slug: "workspaces",
    group: "collaborer",
    number: "14",
    title: "Espaces de travail",
    lead: "Gérer l’isolation organisationnelle, les membres, invitations, crédits, abonnements et clés fournisseur.",
    readingTime: "9 min",
    keywords: ["workspace", "espace", "membre", "invitation", "owner", "byok"],
    sections: [
      {
        title: "Frontière de tenant",
        blocks: [
          { type: "paragraph", text: "L’espace de travail est la frontière principale d’Avatawork. Les ressources, crédits, abonnements, membres et clés BYOK y sont rattachés. Changer d’espace modifie donc le contexte de toutes les surfaces." },
          { type: "callout", kind: "success", title: "Sélecteur complet", text: "Le sélecteur affiche l’espace courant une seule fois comme « Sélectionné » et propose une action de changement pour chaque autre espace autorisé." },
        ],
      },
      {
        title: "Propriétaire et membres",
        blocks: [
          { type: "table", headers: ["Rôle d’espace", "Responsabilités principales"], rows: [
            ["Propriétaire", "Facturation, membres, transfert, configuration de l’espace"],
            ["Membre", "Accès aux fonctionnalités et ressources selon les grants"],
            ["Admin plateforme", "Administration globale, avec audit des accès privés"],
          ] },
          { type: "list", items: [
            "Inviter uniquement les adresses nécessaires.",
            "Retirer rapidement les personnes qui quittent l’organisation.",
            "Transférer la propriété avant de supprimer le compte propriétaire.",
            "Contrôler l’impact sur les ressources personnelles lors du départ d’un membre.",
          ] },
        ],
      },
      {
        title: "BYOK",
        blocks: [
          { type: "paragraph", text: "Bring Your Own Key permet à un espace de fournir ses propres clés OpenAI ou Anthropic lorsque la politique d’instance l’autorise. Ces clés sont chiffrées par enveloppe avant persistance." },
          { type: "callout", kind: "danger", title: "Trois clés différentes", text: "Une clé BYOK appelle un fournisseur IA. Une clé API utilisateur appelle l’API Avatawork. Le JWT interne signe les sessions. Elles ne sont jamais interchangeables." },
        ],
      },
    ],
  },
  {
    slug: "partage-acces",
    group: "collaborer",
    number: "15",
    title: "Partage et contrôle d’accès",
    lead: "Attribuer le droit minimum nécessaire et comprendre l’héritage des Dossiers, les liens et la publication.",
    readingTime: "11 min",
    keywords: ["permission", "partage", "viewer", "commenter", "editor", "manager", "owner", "héritage"],
    sections: [
      {
        title: "Rôles effectifs",
        blocks: [
          { type: "table", headers: ["Capacité", "Viewer", "Commenter", "Editor", "Manager", "Owner/Admin"], rows: [
            ["Lire, télécharger, utiliser", "Oui", "Oui", "Oui", "Oui", "Oui"],
            ["Commenter", "—", "Oui", "Oui", "Oui", "Oui"],
            ["Modifier ou exécuter", "—", "—", "Oui", "Oui", "Oui"],
            ["Déplacer, partager, publier", "—", "—", "—", "Oui", "Oui"],
            ["Restaurer, purger, transférer", "—", "—", "—", "—", "Oui"],
          ] },
          { type: "paragraph", text: "Owner est dérivé du propriétaire et Admin du rôle plateforme. Ils ne sont pas enregistrés comme grants. Le rôle effectif est le plus élevé entre propriété, partage direct, partage à l’espace et héritage." },
        ],
      },
      {
        title: "Portées",
        blocks: [
          { type: "cards", items: [
            { title: "Privée", text: "Propriétaire et Admin plateforme uniquement." },
            { title: "Restreinte", text: "Propriétaire, Admin et membres explicitement autorisés.", accent: "info" },
            { title: "Espace", text: "Membres de l’espace selon le rôle défini.", accent: "success" },
            { title: "Lien public", text: "Projection externe distincte des droits internes.", accent: "warning" },
          ] },
        ],
      },
      {
        title: "Héritage et liens de Dossier",
        blocks: [
          { type: "paragraph", text: "Une ressource contenue hérite des droits de tous ses Dossiers ancêtres, tout en conservant son propriétaire et ses grants directs. Un lien de Dossier est une référence, pas une nouvelle contenance." },
          { type: "table", headers: ["Mode de lien", "Propagation"], rows: [
            ["locked", "Aucun droit et aucune métadonnée de cible sans autorisation"],
            ["viewer", "Les principaux du Dossier obtiennent Viewer sur la cible"],
            ["folder_role", "Le rôle du Dossier est reproduit, plafonné à Editor"],
          ] },
          { type: "callout", kind: "warning", title: "Prévisualiser avant de déplacer", text: "Un déplacement peut modifier les droits hérités de tout un sous-arbre. Utilisez l’aperçu d’impact avant confirmation." },
        ],
      },
    ],
  },
  {
    slug: "compte-confidentialite",
    group: "collaborer",
    number: "16",
    title: "Compte et confidentialité",
    lead: "Gérer son profil, ses sessions, ses clés API, ses mémoires et la suppression définitive du compte.",
    readingTime: "8 min",
    keywords: ["compte", "profil", "mot de passe", "api key", "suppression", "privacy", "mémoire"],
    sections: [
      {
        title: "Paramètres personnels",
        blocks: [
          { type: "list", items: [
            "Identité, avatar, langue et préférences d’interface.",
            "Mot de passe et méthodes d’authentification disponibles.",
            "Clé API utilisateur pour les intégrations programmatiques.",
            "Mémoires personnelles et préférences utilisées par les expériences IA.",
            "Historique et ressources dont vous êtes propriétaire.",
          ] },
          { type: "callout", kind: "info", title: "Menu adapté au rôle", text: "Les sections réservées à l’administration et leurs séparateurs ne sont pas affichés aux utilisateurs non administrateurs." },
        ],
      },
      {
        title: "Supprimer son compte",
        blocks: [
          { type: "steps", items: [
            { title: "Préparer", text: "Exporter ce qui doit être conservé et vérifier les espaces dont vous êtes propriétaire." },
            { title: "Transférer", text: "Transférer la propriété des espaces et ressources qui doivent survivre." },
            { title: "Confirmer", text: "Saisir la confirmation demandée ; l’action est protégée contre le clic accidentel." },
            { title: "Traitement", text: "Avatawork applique la politique d’effacement, les délais et éventuels legal holds configurés." },
          ] },
          { type: "callout", kind: "danger", title: "Action permanente", text: "La suppression du compte ne doit être lancée qu’après transfert des responsabilités. Les sauvegardes, journaux et sous-traitants suivent des politiques séparées de rétention et d’effacement." },
        ],
      },
      {
        title: "Sécurité des sessions",
        blocks: [
          { type: "paragraph", text: "Les cookies de session sensibles sont HttpOnly et SameSite. Les jetons possèdent une expiration. L’authentification par query string est désactivée sauf activation explicite et contrôlée." },
        ],
      },
    ],
  },
  {
    slug: "administration-generale",
    group: "administrer",
    number: "17",
    title: "Administration générale",
    lead: "Configurer l’identité de l’instance, les fonctionnalités, les politiques, les langues et l’expérience publique.",
    readingTime: "10 min",
    keywords: ["admin", "configuration", "branding", "pwa", "logo", "general", "features"],
    sections: [
      {
        title: "Checklist de configuration",
        blocks: [
          { type: "table", headers: ["Zone", "À vérifier"], rows: [
            ["Général", "Nom, domaine, SSL, page par défaut, métadonnées"],
            ["Apparence", "Logos clair/sombre, couleurs, favicon et thème"],
            ["Fonctionnalités", "Surfaces accessibles, API, uploads et limites"],
            ["Modèles", "Fournisseurs, modèles, capacités, prix et disponibilité"],
            ["Comptes", "Inscription, vérification email, mot de passe, OAuth"],
            ["Facturation", "Devise, mode d’usage, plans, paiements et taxes"],
            ["Stockage", "Local ou extension, fichiers privés et URLs sécurisées"],
            ["Politiques", "Confidentialité, rétention, suppression et consentement"],
          ] },
        ],
      },
      {
        title: "Marque, PWA et scripts",
        blocks: [
          { type: "list", items: [
            "Fournir des logos lisibles sur fond clair et sombre.",
            "Utiliser des icônes PWA carrées aux dimensions demandées.",
            "Configurer nom court, couleur de thème et comportement d’installation.",
            "Limiter les scripts personnalisés aux intégrations auditées.",
            "Tester les thèmes et extensions après chaque mise à jour.",
          ] },
          { type: "callout", kind: "danger", title: "Scripts personnalisés", text: "Du HTML, CSS ou JavaScript injecté dans les pages peut contourner les garanties de l’interface, dégrader les performances ou exposer des données. Réservez cette capacité aux administrateurs de confiance." },
        ],
      },
      {
        title: "Page d’état",
        blocks: [
          { type: "paragraph", text: "La page d’état permet de contrôler l’environnement, le cache, OPcache, la présence du cache de routes et la version des assets sans révéler de chemin ni de secret." },
          { type: "tags", items: ["ENV prod", "Cache actif", "OPcache", "Routes compilées", "Version assets", "Build SHA"] },
        ],
      },
    ],
  },
  {
    slug: "modeles-integrations",
    group: "administrer",
    number: "18",
    title: "Modèles et intégrations IA",
    lead: "Connecter les fournisseurs réellement pris en charge, enregistrer les modèles et exposer uniquement les capacités testées.",
    readingTime: "12 min",
    keywords: ["openai", "anthropic", "xai", "cohere", "ollama", "fal", "luma", "stability", "integration"],
    sections: [
      {
        title: "Fournisseurs pris en charge",
        blocks: [
          { type: "table", headers: ["Famille", "Fournisseurs observés dans Avatawork"], rows: [
            ["Texte et multimodal", "OpenAI, Anthropic, xAI, Cohere, AI/ML API, OpenRouter, compatibles OpenAI"],
            ["Image et vidéo", "fal.ai, Luma, Stability AI, Clipdrop"],
            ["Voix", "ElevenLabs, Speechify, Google Cloud TTS, Azure Speech"],
            ["Local", "Ollama"],
            ["Recherche et ingestion", "Serper, SearchAPI, Firecrawl et outils web internes"],
          ] },
          { type: "callout", kind: "neutral", title: "Capacité ≠ fournisseur", text: "Un fournisseur peut offrir plusieurs modèles et chaque modèle plusieurs capacités. Le registre doit déclarer explicitement texte, vision, outils, raisonnement, image, vidéo, audio ou embeddings." },
        ],
      },
      {
        title: "Ajouter un modèle",
        blocks: [
          { type: "steps", items: [
            { title: "Configurer le fournisseur", text: "Saisir l’endpoint et les credentials dans la zone d’administration appropriée." },
            { title: "Déclarer le modèle", text: "Identifiant exact, nom lisible, capacités, limites de contexte et paramètres autorisés." },
            { title: "Définir le coût", text: "Renseigner les conversions de crédits par unité d’usage." },
            { title: "Tester", text: "Valider une requête minimale, le streaming, les erreurs et les médias si applicables." },
            { title: "Exposer", text: "Activer le modèle globalement puis dans les plans concernés." },
          ] },
        ],
      },
      {
        title: "Serveurs compatibles OpenAI",
        blocks: [
          { type: "list", items: [
            "Utiliser une URL de base HTTPS et un certificat valide.",
            "Vérifier le format exact des identifiants de modèles.",
            "Déclarer seulement les paramètres réellement supportés.",
            "Tester l’état désactivé du raisonnement, le streaming et les générateurs incomplets.",
            "Normaliser les erreurs sans exposer la réponse brute du fournisseur à l’utilisateur.",
          ] },
          { type: "callout", kind: "warning", title: "Compatibilité partielle", text: "Une API qui ressemble à OpenAI peut diverger sur les outils, le streaming, l’audio, les images ou le raisonnement. Testez chaque capacité séparément." },
        ],
      },
    ],
  },
  {
    slug: "facturation-credits",
    group: "administrer",
    number: "19",
    title: "Facturation, plans et crédits",
    lead: "Configurer la monétisation, les limites d’usage et les deux modes de mesure sans réécrire les abonnements existants.",
    readingTime: "11 min",
    keywords: ["billing", "credits", "plans", "subscription", "session", "unpaced", "stripe", "paypal"],
    sections: [
      {
        title: "Deux modes d’usage",
        blocks: [
          { type: "cards", items: [
            { title: "Unpaced", text: "Chaque opération consomme des crédits selon le modèle, la capacité et l’unité. Aucune fenêtre de session ne cadence l’usage.", accent: "info" },
            { title: "Session", text: "L’usage est regroupé dans une fenêtre de session avec affichage monétaire et rythme de consommation associé.", accent: "success" },
          ] },
          { type: "callout", kind: "warning", title: "Choix global", text: "Le mode d’usage est un réglage de site. Vérifiez son impact sur l’affichage, les limites quotidiennes, les plans et l’information client avant de le changer." },
        ],
      },
      {
        title: "Crédit unifié",
        blocks: [
          { type: "paragraph", text: "Le crédit est l’unité commune qui rend comparables tokens, images, secondes audio et générations vidéo. Chaque modèle possède un ratio de conversion ; l’interface peut présenter une estimation avant l’action." },
          { type: "list", items: [
            "Réserver les crédits avant une opération externe coûteuse.",
            "Ajuster ou libérer la réservation après succès ou échec.",
            "Tester les retries afin d’éviter une double consommation.",
            "Afficher les limites et le solde de manière compréhensible.",
          ] },
        ],
      },
      {
        title: "Plans, snapshots et abonnements",
        blocks: [
          { type: "paragraph", text: "Un plan décrit l’offre actuelle. Lors d’une souscription, Avatawork crée un snapshot qui fige les conditions applicables. Modifier le plan ne réécrit donc pas implicitement les abonnements existants." },
          { type: "table", headers: ["Objet", "Rôle"], rows: [
            ["Plan", "Offre commercialisée aujourd’hui"],
            ["Snapshot", "Version immuable des droits et tarifs souscrits"],
            ["Subscription", "Relation entre workspace, snapshot et période"],
            ["Order", "Tentative ou preuve de paiement"],
            ["Coupon", "Règle de remise bornée"],
          ] },
        ],
      },
      {
        title: "Paiements",
        blocks: [
          { type: "paragraph", text: "Stripe et PayPal sont les intégrations centrales observées ; Paystack est fourni comme extension. Les paiements hors ligne restent protégés par une garde désactivée par défaut." },
          { type: "callout", kind: "danger", title: "Webhooks financiers", text: "Valider la signature, l’idempotence, le montant, la devise et la relation avec la commande avant toute attribution de crédits ou activation d’abonnement." },
        ],
      },
    ],
  },
  {
    slug: "authentification-email",
    group: "administrer",
    number: "20",
    title: "Authentification et e-mails",
    lead: "Configurer l’inscription, les fournisseurs d’identité, CAPTCHA, SMTP et les modèles de messages transactionnels.",
    readingTime: "10 min",
    keywords: ["authentication", "oauth", "google", "github", "linkedin", "captcha", "smtp", "email"],
    sections: [
      {
        title: "Politiques de compte",
        blocks: [
          { type: "list", items: [
            "Décider si l’inscription publique est ouverte.",
            "Exiger ou non la vérification de l’adresse e-mail.",
            "Appliquer la longueur minimale de mot de passe configurée.",
            "Choisir le plan ou l’espace attribué à l’arrivée.",
            "Activer CAPTCHA sur les surfaces exposées à l’abus.",
          ] },
        ],
      },
      {
        title: "Fournisseurs d’identité",
        blocks: [
          { type: "paragraph", text: "Avatawork dispose d’adaptateurs observés pour Google, GitHub et LinkedIn. Chaque intégration nécessite une application OAuth, une URL de callback exacte, un client ID et un secret stocké de manière sécurisée." },
          { type: "callout", kind: "warning", title: "Callback strict", text: "Ne réutilisez pas une URL approximative entre environnements. Vérifiez domaine, HTTPS, chemin, state, nonce et expiration de la transaction OAuth." },
        ],
      },
      {
        title: "SMTP et modèles d’e-mails",
        blocks: [
          { type: "steps", items: [
            { title: "Configurer le transport", text: "Hôte, port, chiffrement, identifiants et adresse d’envoi." },
            { title: "Envoyer un test", text: "Vérifier délivrabilité, nom d’expéditeur et encodage UTF-8." },
            { title: "Adapter les modèles", text: "Bienvenue, vérification, récupération de compte et invitations d’espace." },
            { title: "Tester les langues", text: "Chaque catalogue doit produire un sujet et un corps complets." },
          ] },
          { type: "callout", kind: "danger", title: "Récupération de compte", text: "Les liens doivent expirer, être à usage unique et pointer vers le domaine configuré. Aucun secret, mot de passe ou jeton complet ne doit apparaître dans les logs." },
        ],
      },
    ],
  },
  {
    slug: "stockage-securite",
    group: "administrer",
    number: "21",
    title: "Stockage, sécurité et données",
    lead: "Protéger les uploads, secrets, fichiers privés et données multi-tenant tout au long de leur cycle de vie.",
    readingTime: "13 min",
    keywords: ["storage", "upload", "security", "secure urls", "private", "s3", "backup", "encryption"],
    sections: [
      {
        title: "Zones de stockage",
        blocks: [
          { type: "table", headers: ["Zone", "Contenu", "Reconstruction"], rows: [
            ["public/", "Assets et fichiers explicitement publics", "Assets reconstruisibles"],
            ["var/private/uploads", "Uploads privés", "Sauvegarde obligatoire"],
            ["var/private/embeddings", "Index et artefacts sémantiques", "Selon source et moteur"],
            ["var/cache", "Caches applicatifs", "Oui"],
            ["var/log", "Journaux techniques", "Politique de rétention"],
            ["Stockage objet", "Backend fourni par extension S3-compatible", "Selon fournisseur"],
          ] },
        ],
      },
      {
        title: "Défense des uploads",
        blocks: [
          { type: "list", items: [
            "Limiter la taille du corps et du fichier.",
            "Contrôler extension, MIME détecté et signature réelle.",
            "Bloquer les traversées de chemin et noms dangereux.",
            "Borner les archives Office contre les zip bombs.",
            "Assainir les SVG et autres formats actifs.",
            "Stocker les fichiers sensibles hors du document root.",
          ] },
          { type: "callout", kind: "danger", title: "Ne jamais faire confiance au nom", text: "Une extension autorisée ou un Content-Type envoyé par le navigateur ne prouve pas la nature du fichier. La validation doit s’appuyer sur le contenu réel." },
        ],
      },
      {
        title: "URLs sécurisées et stockage local",
        blocks: [
          { type: "paragraph", text: "Les URLs sécurisées utilisent un jeton et une durée limitée. Elles sont particulièrement adaptées à un stockage objet. Sur stockage local, testez soigneusement le routage et les permissions avant d’activer le regroupement ou les URLs signées." },
          { type: "callout", kind: "warning", title: "Après changement de stockage", text: "Tester un nouvel upload, son affichage, son téléchargement, son partage et sa suppression. Une configuration correcte pour les nouveaux fichiers ne répare pas automatiquement les anciens." },
        ],
      },
      {
        title: "Secrets et isolation",
        blocks: [
          { type: "paragraph", text: "Les secrets de bootstrap restent dans l’environnement. Les secrets administrables sont chiffrés dans les options. Les clés BYOK utilisent un chiffrement par enveloppe. Toute requête de ressource doit filtrer par espace et autorisation, même si l’identifiant est difficile à deviner." },
        ],
      },
    ],
  },
  {
    slug: "prerequis-installation",
    group: "exploiter",
    number: "22",
    title: "Prérequis et installation",
    lead: "Préparer un serveur compatible et installer Avatawork avec un document root, des secrets et des dépendances correctement isolés.",
    readingTime: "24 min",
    keywords: ["installation", "server", "php", "mysql", "nginx", "apache", "composer", "vite"],
    sections: [
      {
        title: "Prérequis serveur",
        blocks: [
          { type: "stats", items: [
            { label: "PHP", value: "8.2+", detail: "Version maintenue recommandée" },
            { label: "MySQL", value: "8.0+", detail: "Chemin de production" },
            { label: "Mémoire", value: "2 Go+", detail: "À ajuster selon charge et médias" },
            { label: "CPU", value: "2 vCPU+", detail: "Base recommandée" },
          ] },
          { type: "tags", items: ["ctype", "curl", "dom", "fileinfo", "intl", "json", "libxml", "mbstring", "openssl", "pcre", "phar", "simplexml", "tokenizer", "xml", "xmlwriter", "zip", "pdo_mysql"] },
          { type: "paragraph", text: "Apache et Nginx sont les serveurs principaux. Le VPS est recommandé pour maîtriser PHP-FPM, cron, OPcache, logs, sauvegardes et limites d’upload." },
        ],
      },
      {
        title: "Document root",
        blocks: [
          { type: "callout", kind: "danger", title: "Pointer uniquement vers public/", text: "Le domaine ne doit jamais exposer la racine du dépôt, .env, vendor, var/private ou les fichiers de configuration. Toutes les requêtes applicatives sont réécrites vers public/index.php." },
          { type: "code", label: "Topologie minimale", code: "/var/www/avatawork/\n├── bin/\n├── bootstrap/\n├── config/\n├── resources/\n├── src/\n├── var/\n└── public/        ← document root HTTP" },
        ],
      },
      {
        title: "Installation standard",
        blocks: [
          { type: "steps", items: [
            { title: "Déployer les sources", text: "Extraire ou cloner Avatawork hors du répertoire public exposé." },
            { title: "Installer PHP", text: "Exécuter Composer en mode production avec autoloader optimisé." },
            { title: "Configurer l’environnement", text: "Copier .env.example vers .env et renseigner base, JWT, chiffrement, domaine et environnement." },
            { title: "Préparer la base", text: "Créer une base et un utilisateur dédiés, puis lancer les migrations." },
            { title: "Compiler les assets", text: "Installer les dépendances npm et produire le build Vite." },
            { title: "Réchauffer le cache", text: "Compiler routes, métadonnées Doctrine, proxies et templates Twig." },
            { title: "Configurer le web et cron", text: "Pointer vers public/, activer HTTPS et planifier cron.php." },
          ] },
          { type: "code", label: "Commandes de référence", code: "composer install --no-dev --optimize-autoloader\nnpm ci\nnpm run build\nphp bin/console migrations:migrate --no-interaction\nphp bin/console app:cache:warm --clear" },
        ],
      },
    ],
  },
  {
    slug: "configuration-initiale",
    group: "exploiter",
    number: "23",
    title: "Configuration initiale",
    lead: "Passer d’une installation accessible à une instance réellement opérationnelle, sécurisée et prête pour ses utilisateurs.",
    readingTime: "11 min",
    keywords: ["initial setup", "cron", "domain", "ssl", "environment", "configuration"],
    sections: [
      {
        title: "Ordre recommandé",
        blocks: [
          { type: "steps", items: [
            { title: "Domaine et HTTPS", text: "Configurer le domaine sans protocole dans l’administration et activer SSL uniquement lorsque le certificat fonctionne." },
            { title: "Cron", text: "Planifier cron.php avec l’utilisateur du serveur web et vérifier ses permissions sur var/." },
            { title: "E-mail", text: "Configurer SMTP, l’expéditeur et envoyer un message de test." },
            { title: "Fournisseurs IA", text: "Ajouter les clés système, déclarer les modèles puis tester chaque capacité." },
            { title: "Stockage", text: "Valider un upload privé, un média généré et leur suppression." },
            { title: "Comptes et espaces", text: "Définir inscription, vérification, espace par défaut et limites." },
            { title: "Plans", text: "Choisir le mode d’usage, les crédits et les modèles accessibles." },
            { title: "Santé", text: "Contrôler cache, OPcache, routes, assets et endpoints health." },
          ] },
        ],
      },
      {
        title: "Invariants de production",
        blocks: [
          { type: "code", label: ".env production", code: "ENVIRONMENT=prod\nDEBUG=false\nCACHE=true\nPERFORMANCE_RUM_ENABLED=true\nPERFORMANCE_RUM_SAMPLE_RATE=0.10\nPERFORMANCE_SERVER_SAMPLE_RATE=0.10" },
          { type: "callout", kind: "danger", title: "Échec fermé", text: "Avatawork refuse le démarrage en production si le debug est actif, le cache désactivé ou certains secrets et trousseaux obligatoires invalides." },
        ],
      },
      {
        title: "Test de réception",
        blocks: [
          { type: "list", items: [
            "Créer et vérifier un compte test.",
            "Basculer entre deux espaces autorisés.",
            "Envoyer un Chat avec streaming.",
            "Créer un document Editor et charger son chat intégré.",
            "Uploader puis télécharger un fichier privé.",
            "Exécuter une génération et contrôler les crédits.",
            "Vérifier les e-mails et un callback de paiement en environnement de test.",
            "Contrôler /health/live, /health/ready et /health/version.",
          ] },
        ],
      },
    ],
  },
  {
    slug: "deploiement-mises-a-jour",
    group: "exploiter",
    number: "24",
    title: "Déploiement et mises à jour",
    lead: "Livrer une version traçable, réversible et mesurée sans transformer la production en source de vérité.",
    readingTime: "12 min",
    keywords: ["deploy", "release", "update", "rollback", "backup", "cache warm", "opcache"],
    sections: [
      {
        title: "Source de vérité",
        blocks: [
          { type: "callout", kind: "neutral", title: "Git d’abord", text: "Toute modification doit être versionnée, testée et fusionnée avant la production. public_html est un miroir de déploiement et ne doit jamais devenir la source du code." },
        ],
      },
      {
        title: "Pipeline de release",
        blocks: [
          { type: "steps", items: [
            { title: "Préparer", text: "Construire le paquet depuis le commit exact de main, sans .env, tests, node_modules ni caches." },
            { title: "Valider", text: "Contrôler checksum, version, plateforme PHP, manifest Vite et dépendances de production." },
            { title: "Préflight", text: "Vérifier environnement, base, migration courante, stockage, santé et espace disque." },
            { title: "Sauvegarder", text: "Base, fichiers privés, configuration persistante et état de version." },
            { title: "Basculer", text: "Maintenance courte, synchronisation, migrations, cache warm, activation et reset OPcache." },
            { title: "Prouver", text: "Health checks, version SHA, smoke tests authentifiés et observation des erreurs." },
          ] },
        ],
      },
      {
        title: "Rollback",
        blocks: [
          { type: "paragraph", text: "Conservez la release précédente et son manifest d’assets. Le rollback applicatif doit être atomique. Une migration destructive exige une stratégie de données distincte ; ne supposez jamais qu’un retour de fichiers annule le schéma." },
          { type: "list", items: [
            "Identifier le commit et la release de retour.",
            "Vérifier la compatibilité de la base avec l’ancienne version.",
            "Basculer code et assets ensemble.",
            "Réinitialiser OPcache et réchauffer le cache.",
            "Rejouer les health checks et smoke tests.",
          ] },
        ],
      },
      {
        title: "Sauvegarde restaurable",
        blocks: [
          { type: "paragraph", text: "Une sauvegarde utile associe base, fichiers privés, trousseaux de chiffrement, configuration d’infrastructure et versions exactes des extensions. Les caches, bundles et dépendances peuvent être reconstruits." },
        ],
      },
    ],
  },
  {
    slug: "depannage",
    group: "exploiter",
    number: "25",
    title: "Dépannage",
    lead: "Diagnostiquer les problèmes fréquents sans activer durablement le debug ni exposer les secrets de l’instance.",
    readingTime: "13 min",
    keywords: ["troubleshooting", "404", "500", "assets", "database", "models", "upload", "streaming"],
    sections: [
      {
        title: "Diagnostic par symptôme",
        blocks: [
          { type: "table", headers: ["Symptôme", "Causes probables", "Premier contrôle"], rows: [
            ["CSS/JS absents", "Document root ou manifest incorrect", "public/ et public/.vite/manifest.json"],
            ["404 sur toutes les routes", "Rewrite vers index.php absent", "Configuration Apache/Nginx"],
            ["Erreur base", "Credentials, droits, serveur ou migration", "Connexion CLI et migrations:status"],
            ["Aucun modèle", "Fournisseur, modèle ou plan désactivé", "Admin > Modèles et plan actif"],
            ["Streaming bloqué", "Buffer proxy/PHP ou timeout", "Réponse directe puis configuration proxy"],
            ["Fichier 404", "Stockage, URL sécurisée ou permission", "Nouvel upload et chemin de stockage"],
            ["Image/vidéo absente", "Job fournisseur, CORS ou URL", "État du job et logs normalisés"],
            ["Chat Editor en attente", "Conversation non chargée ou erreur réseau", "Endpoint conversation et bouton Réessayer"],
          ] },
        ],
      },
      {
        title: "Ordre de recherche",
        blocks: [
          { type: "steps", items: [
            { title: "Reproduire", text: "Noter route, rôle, espace, action et heure sans copier de données sensibles." },
            { title: "Contrôler la santé", text: "Liveness, readiness et version réellement servie." },
            { title: "Inspecter le navigateur", text: "Console et réseau : statut, endpoint, manifest et chunk manquant." },
            { title: "Lire les logs", text: "Chercher l’identifiant de corrélation et le code d’erreur normalisé." },
            { title: "Vérifier la configuration", text: "Environnement, cache, domaine, modèle, stockage ou plan selon le symptôme." },
            { title: "Corriger puis prouver", text: "Test ciblé, build, cache warm et smoke test du parcours complet." },
          ] },
        ],
      },
      {
        title: "Debug en production",
        blocks: [
          { type: "callout", kind: "danger", title: "Ne pas laisser DEBUG=true", text: "Le debug peut révéler chemins, requêtes, configuration et données. Avatawork bloque volontairement cette configuration dans un environnement prod valide." },
          { type: "paragraph", text: "Préférez des logs structurés, une fenêtre de reproduction courte en staging et des endpoints de santé qui ne révèlent aucun secret." },
        ],
      },
    ],
  },
  {
    slug: "api",
    group: "developper",
    number: "26",
    title: "API REST",
    lead: "Intégrer Avatawork avec les API utilisateur et administration, une authentification explicite et la sélection d’espace contrôlée.",
    readingTime: "10 min",
    keywords: ["api", "rest", "openapi", "x-api-key", "x-workspace-id", "admin api"],
    sections: [
      {
        title: "Deux surfaces",
        blocks: [
          { type: "cards", items: [
            { title: "API utilisateur", text: "Ressources et actions accessibles dans la portée de l’utilisateur authentifié.", accent: "info" },
            { title: "API administration", text: "Gestion globale réservée aux administrateurs et intégrations de confiance.", accent: "warning" },
          ] },
          { type: "paragraph", text: "Les contrats OpenAPI sont versionnés dans docs/openapi.json et docs/admin-openapi.json. Lorsqu’elles sont activées, les documentations interactives sont accessibles depuis l’application et l’administration." },
        ],
      },
      {
        title: "Authentification et espace",
        blocks: [
          { type: "code", label: "En-têtes conceptuels", code: "X-Api-Key: avatawork_user_key\nX-Workspace-Id: uuid-de-lespace\nAccept: application/json\nContent-Type: application/json" },
          { type: "paragraph", text: "X-Api-Key identifie l’utilisateur. X-Workspace-Id sélectionne un espace auquel il appartient. Le serveur applique ensuite les mêmes règles de ressource que l’interface." },
          { type: "callout", kind: "danger", title: "Ne pas mettre la clé dans l’URL", text: "L’authentification par query string est désactivée par défaut. Les URLs finissent dans historiques, proxies et journaux." },
        ],
      },
      {
        title: "Conventions",
        blocks: [
          { type: "list", items: [
            "Utiliser les identifiants UUID tels que retournés.",
            "Traiter 404 comme ressource absente ou non visible, 403 comme action interdite sur une ressource lisible.",
            "Paginer les listes avec limit, has_more et next_cursor.",
            "Concevoir les webhooks et retries comme idempotents.",
            "Ne jamais se fier à un identifiant opaque comme contrôle d’accès.",
          ] },
        ],
      },
    ],
  },
  {
    slug: "architecture-developpement",
    group: "developper",
    number: "27",
    title: "Architecture et développement local",
    lead: "Comprendre les couches, lancer le projet et modifier Avatawork sans déplacer les règles métier vers l’interface.",
    readingTime: "14 min",
    keywords: ["architecture", "ddd", "php", "twig", "alpine", "react", "tiptap", "local development"],
    sections: [
      {
        title: "Vue d’ensemble du système",
        blocks: [
          { type: "paragraph", text: "Avatawork est une application PHP 8.2 multi-workspace, rendue principalement côté serveur, enrichie par des îlots JavaScript et reliée à des fournisseurs IA, de paiement, d’identité, de recherche et de stockage. Le même bootstrap alimente HTTP, les commandes console, cron et les workers." },
          { type: "code", label: "Flux principal", code: "Navigateur / client API → public/index.php\n→ Bootstrap + conteneur DI → routeur et middleware PSR-15\n→ RequestHandler Presentation → service Application\n→ Domain + repository Infrastructure → MySQL / SQLite / fichiers / providers\n→ ResponsePersistenceFinalizer → réponse" },
        ],
      },
      {
        title: "Carte du dépôt",
        blocks: [
          { type: "table", headers: ["Chemin", "Responsabilité"], rows: [
            ["bootstrap/", "Environnement, conteneur, autoload et démarrage"],
            ["config/", "Providers, bootstrappers, Doctrine et registre de modèles"],
            ["src/", "Domaines métier, application, infrastructure et Presentation"],
            ["resources/views/", "Layouts, pages, sections et snippets Twig"],
            ["resources/assets/", "Sources JavaScript et CSS compilées par Vite"],
            ["migrations/mysql et sqlite", "Historique d’évolution des deux drivers"],
            ["packages/", "Sources des plugins et thèmes maintenus dans le dépôt"],
            ["extra/extensions/", "Copies installées et consommées au runtime"],
            ["tests/ et scripts/", "Tests, contrôles QA, sécurité et supply chain"],
            ["var/", "Cache, logs, rapports et données privées générées"],
          ] },
        ],
      },
      {
        title: "Architecture modulaire",
        blocks: [
          { type: "table", headers: ["Couche", "Responsabilité", "Exemples"], rows: [
            ["Domain", "Entités, valeurs, règles, événements et contrats", "Workspace, Plan, WorkFolder, Message"],
            ["Application", "Cas d’usage, commandes et orchestration", "Création, import, réservation, suppression"],
            ["Infrastructure", "Doctrine, fichiers, fournisseurs et adaptateurs", "Repositories, mail, IA, paiement"],
            ["Presentation", "Routes, validation, autorisation, API et Twig", "RequestHandlers et Resources"],
          ] },
          { type: "callout", kind: "info", title: "La règle survit à l’interface", text: "Une règle qui doit rester vraie depuis HTTP, cron, console ou un plugin appartient au domaine ou à l’application. Le handler traduit la requête ; il ne devient pas le propriétaire du métier." },
        ],
      },
      {
        title: "Modules structurants",
        blocks: [
          { type: "table", headers: ["Famille", "Modules"], rows: [
            ["Identité et tenant", "User, Workspace, Option, Affiliate"],
            ["IA et connaissances", "Ai, Assistant, Dataset, File, Preset, Voice"],
            ["Travail et livrables", "WorkFolder, ClientPresentation, VisualStudio, Progression"],
            ["Commerce", "Billing, Publication, Chatbot"],
            ["Socle", "Shared, Category, Import, Stat, Cron, Plugin, Presentation"],
          ] },
          { type: "paragraph", text: "Workspace est la frontière multi-tenant. Un UUID ou X-Workspace-Id ne confère jamais un droit : chaque repository/handler doit relier identité, appartenance, ressource et action autorisée." },
        ],
      },
      {
        title: "Front-end hybride",
        blocks: [
          { type: "cards", items: [
            { title: "Twig", text: "HTML initial, layouts, pages et composants serveur." },
            { title: "Alpine.js", text: "Interactions locales, stores et îlots de page.", accent: "info" },
            { title: "React", text: "Surfaces riches comme Visual Studio et XYFlow.", accent: "success" },
            { title: "Tiptap", text: "Documents structurés, outils de blocs et sélection.", accent: "warning" },
          ] },
          { type: "paragraph", text: "Vite compile les entrées, le CSS, les catalogues de langue et les icônes. Les modules spécialisés chargent leur JavaScript et leur CSS au premier besoin afin de préserver un socle léger." },
          { type: "callout", kind: "neutral", title: "Avatawork n’est pas une SPA monolithique", text: "Conservez Twig et Alpine pour les parcours standards. React est réservé aux interactions dont la complexité justifie un arbre de composants et un état riche." },
        ],
      },
      {
        title: "Préparer le poste",
        blocks: [
          { type: "table", headers: ["Composant", "Référence"], rows: [
            ["PHP", "8.2 minimum avec sodium et le driver PDO choisi"],
            ["Composer", "Version 2 ; 2.10.2 dans la CI de référence"],
            ["Node/npm", "Compatibles lockfile/Vite ; npm ci pour une installation reproductible"],
            ["Base", "SQLite local/test ou MySQL recommandé en production"],
          ] },
          { type: "code", label: "Vérification", code: "composer check-platform-reqs\nphp -m\nphp -r \"echo PHP_VERSION, PHP_EOL;\"\nnode --version\nnpm --version" },
          { type: "callout", kind: "danger", title: "Vérifier ext-sodium", text: "Le platform override de Composer ne charge pas l’extension. Sans sodium, le chiffrement de secrets et le démarrage sécurisé ne sont pas garantis." },
        ],
      },
      {
        title: "Installer depuis le clone",
        blocks: [
          { type: "code", label: "Dépendances et environnement", code: "git config core.hooksPath .githooks\ncomposer install\nnpm ci\n# Copier .env.example vers .env\n# Configurer ENVIRONMENT, DB_DRIVER, base, JWT et trousseaux locaux" },
          { type: "code", label: "Base et presets", code: "php bin/console migrations:status\nphp bin/console migrations:migrate --no-interaction\nphp bin/console app:import:presets" },
          { type: "callout", kind: "info", title: "Installateur ou CLI", text: "Avec ENVIRONMENT=install, /install contrôle la plateforme et crée le premier administrateur. La CLI convient aux migrations, mais n’insérez jamais un compte ou un hash directement en base." },
        ],
      },
      {
        title: "Lancer avec HMR",
        blocks: [
          { type: "code", label: ".env développement", code: "ENVIRONMENT=dev\nDEBUG=true\nCACHE=false\nHMR=1\nASSETS_SERVER=http://localhost:5173" },
          { type: "code", label: "Terminal assets", code: "npm run dev" },
          { type: "paragraph", text: "Servez public/ avec un vhost local ou un routeur qui renvoie les chemins applicatifs vers public/index.php. Un php -S utilisant seulement -t public peut ne pas reproduire les rewrites d’Apache/Nginx ; testez une route profonde et un header Authorization." },
          { type: "code", label: "Valider aussi sans HMR", code: "npm run build\n# Puis HMR=0 et ASSETS_SERVER retiré\nphp bin/console app:cache:warm --clear" },
        ],
      },
      {
        title: "Cycle d’un changement",
        blocks: [
          { type: "steps", items: [
            { title: "Localiser", text: "Trouver le module, la route, le repository et les tests existants avec rg." },
            { title: "Définir l’invariant", text: "Écrire ce qui doit rester vrai pour chaque rôle, workspace et état d’erreur." },
            { title: "Modifier la bonne couche", text: "Domain/Application pour la règle, Infrastructure pour l’adaptateur, Presentation pour le contrat." },
            { title: "Tester ciblé", text: "Commencer par le scénario qui démontre la régression ou la nouvelle règle." },
            { title: "Vérifier les contrats", text: "OpenAPI, migrations, assets, configuration, sécurité et documentation selon le périmètre." },
            { title: "Livrer", text: "Branche, commits cohérents, Pull Request, CI et déploiement du commit exact." },
          ] },
        ],
      },
      {
        title: "Qualité avant Pull Request",
        blocks: [
          { type: "code", label: "Socle de validation", code: "composer analyse\ncomposer qa:uploads\ncomposer qa:sqlite\nnpm run test:unit\nnpm run build\nnpm run qa:performance\nphp bin/sync-openapi-routes.php --check\ngit diff --check" },
          { type: "list", items: [
            "Ajouter les Playwright ciblés lorsque le changement touche un parcours navigateur.",
            "Exécuter les portes fal.ai, Visual Studio, supply chain ou SBOM lorsque leur périmètre change.",
            "Tester les refus inter-workspace, les retries et les erreurs fournisseurs, pas uniquement le succès.",
            "Ne pas commiter bundles générés, caches, logs, secrets, vendor ou node_modules comme source.",
          ] },
        ],
      },
      {
        title: "Guides développeur détaillés",
        blocks: [
          { type: "paragraph", text: "La section Développer se poursuit avec des guides séparés pour l’environnement local complet, le backend modulaire, le front-end/Vite, Doctrine, les plugins, les thèmes/Twig, les traductions et les portes CI. Utilisez ce guide comme carte, puis ouvrez le chapitre spécialisé pour les commandes et matrices détaillées." },
        ],
      },
    ],
  },
  {
    slug: "extensions-localisation",
    group: "developper",
    number: "28",
    title: "Extensions, thèmes et localisation",
    lead: "Étendre Avatawork sans modifier les copies runtime ni casser les mises à jour, les traductions ou le design system.",
    readingTime: "12 min",
    keywords: ["plugin", "theme", "extension", "localization", "translation", "po", "twig", "vite"],
    sections: [
      {
        title: "Packages et extensions",
        blocks: [
          { type: "paragraph", text: "Les sources développées avec le dépôt vivent sous packages/. Les copies installées vivent sous extra/extensions/ et représentent l’état runtime. Le plugin Composer Avatawork gère leur installation." },
          { type: "callout", kind: "danger", title: "Ne pas modifier la copie installée", text: "Une correction faite directement dans extra/extensions peut disparaître au prochain install ou update. Modifiez la source du package, testez-la puis réinstallez-la." },
        ],
      },
      {
        title: "Responsabilités d’un plugin",
        blocks: [
          { type: "list", items: [
            "Déclarer son point d’entrée, ses dépendances et sa compatibilité.",
            "Enregistrer services, routes, options et navigation sans ordre implicite fragile.",
            "Valider les uploads et secrets avec les services du socle.",
            "Appliquer l’isolation workspace et le contrôle d’accès unifié.",
            "Fournir migrations, tests, désinstallation et documentation de rollback.",
          ] },
        ],
      },
      {
        title: "Thèmes",
        blocks: [
          { type: "paragraph", text: "Un thème fournit vues Twig et assets Vite. Il doit préserver les contrats de données, l’accessibilité, les états loading/error et l’API de classes d’icônes ti ti-*. Les icônes dynamiques doivent être déclarées ou demander le fallback complet." },
          { type: "list", items: [
            "Ne pas embarquer tout le CSS spécialisé dans le socle global.",
            "Charger Inter globalement et les polices éditoriales uniquement où nécessaire.",
            "Tester clair, sombre, mobile, reduced motion et navigation clavier.",
            "Vérifier que hidden et les variantes dark gardent priorité sur les glyphes d’icônes.",
          ] },
        ],
      },
      {
        title: "Localisation",
        blocks: [
          { type: "steps", items: [
            { title: "Extraire", text: "Recenser les chaînes Twig, PHP et JavaScript statiques." },
            { title: "Traduire", text: "Mettre à jour les catalogues .po et les métadonnées de langue." },
            { title: "Déclarer le dynamique", text: "Ajouter à l’allowlist versionnée les clés impossibles à découvrir statiquement." },
            { title: "Générer", text: "Produire un catalogue JSON hashé par langue pour les îlots JavaScript." },
            { title: "Tester", text: "Vérifier interface, e-mails, dates, nombres et fallback." },
          ] },
          { type: "code", label: "Assets de localisation", code: "npm run assets:locales\nnpm run build" },
        ],
      },
    ],
  },
];

const allGuides = [...baseGuides, ...extendedGuides];

export const guides: Guide[] = groupMeta
  .flatMap((group) => allGuides.filter((guide) => guide.group === group.id))
  .map((guide, index) => ({
    ...guide,
    number: String(index + 1).padStart(2, "0"),
  }));
