<?php
// Local visual recipe: renders production Twig; never calls a mission API.
require dirname(__DIR__) . '/bootstrap/autoload.php';
$root = dirname(__DIR__);
$twig = new Twig\Environment(new Twig\Loader\FilesystemLoader($root.'/resources/views'), ['autoescape'=>'html']);
$twig->addFunction(new Twig\TwigFunction('__', fn($value)=>$value));
$manifest=json_decode(file_get_contents($root.'/public/.vite/manifest.json'),true);
$styles=[]; $alpine='';
foreach($manifest as $key=>$entry){
    if($key === 'resources/assets/css/index.css') $styles[$entry['file']]=true;
    if(str_starts_with($key,'_module.esm-')) $alpine=$entry['file'];
}
$head=''; foreach(array_keys($styles) as $css) $head.='<link rel="stylesheet" href="/'.$css.'">';
$component=$twig->render('snippets/chat/message-requests.twig',['ref'=>'message']);
$colors=$twig->render('snippets/css-variables.twig', ['option'=>['color_scheme'=>['accent'=>['rgb'=>'0 0 0'],'accent_content'=>['rgb'=>'255 255 255']]]]);
$html='<!doctype html><html lang="fr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Recette composants chat</title>'.$head.$colors.'<style>[x-cloak]{display:none!important}body{background:var(--color-main);color:var(--color-content)}</style><body><main class="max-w-3xl mx-auto p-6 grid gap-8" x-data="recipe"><h1 class="text-xl font-medium">Recette visuelle du chat — données fictives</h1><p role="status" x-text="notice"></p>'.$component.'</main><script type="module">import {m as Alpine} from "/'.$alpine.'";
Alpine.data("recipe",()=>({message:{},notice:"Aucune action réelle ne sera exécutée.",busy:false,
requests:[
{id:"single",type:"question",operation:{arguments:{question:"Quel format préférez-vous pour le compte rendu ?",options:["Une synthèse courte pour l’équipe", "Un rapport détaillé avec les décisions et les responsables de chaque action"]}}},
{id:"multiple",type:"question",operation:{arguments:{multiple:true,question:"Quels éléments souhaitez-vous inclure ?",options:["Décisions prises", "Risques et points à clarifier", "Actions à réaliser avant le prochain comité de pilotage"]}}},
{id:"approval",type:"approval",operation:{context:{account_label:"Espace de démonstration",destination:"/Documents/Projets/Compte-rendu-du-comité-de-pilotage-et-suivi-des-actions-septembre-2026.md"}}}
],messageRequests(){return this.requests},messageController(){return this},canSteer(){return true},questionText(o){return o.arguments.question},questionOptions(o){return o.arguments.options.map((value,id)=>({id,value}))},operationName(){return "Enregistrer le document"},operationFields(){return [{id:1,key:"Document",value:"Compte rendu du comité de pilotage"},{id:2,key:"Modification proposée",value:"Ajouter les décisions et le tableau des actions.\nConserver les informations existantes."}]},respondToMessage(m,r,a){this.notice="Simulation : "+r.id+" — "+JSON.stringify(a)} }));Alpine.start();</script></body></html>';
file_put_contents($root.'/public/chat-ui-recipe.html',$html);
echo "public/chat-ui-recipe.html\n";
