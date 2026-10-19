<?php

declare(strict_types=1);

/**
 * Asks a set of business questions to the real chat (documents tool, citation
 * guard, citations) and scores each answer: the expected document cited and
 * its facts present, or an abstention when the answer is in no document or in
 * a document the account may not open.
 *
 *   php bin/evaluate-knowledge.php --workspace=<uuid> --member=<uuid> [--owner=<uuid>]
 *       --questions=var/knowledge-eval/questions.json [--model=<chat model>] [--from=0] [--count=30]
 *
 * The question set quotes the workspace's own documents: keep it under var/,
 * out of the repository. Each question is a real conversation, billed to the
 * workspace like any other, and costs Pinecone context tokens (~15 000).
 *
 * Question: {"id","as":"member|owner","expect":"answer|abstain","question",
 *            "document" (or "documents" when several state it),"facts":[["30 jours","30"],…]}
 *            or, for an abstention, optional "forbidden_document" and "forbidden_fact".
 */

use Ai\Application\Commands\CreateConversationCommand;
use Ai\Application\Commands\GenerateMessageCommand;
use Ai\Application\Services\WorkspaceKnowledgeCitationGuard;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Parts\SourcePart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Shared\Domain\ValueObjects\Id;

$options = getopt('', ['workspace:', 'member:', 'owner::', 'questions:', 'model::', 'from::', 'count::']);
foreach (['workspace', 'member', 'questions'] as $required) {
    if (empty($options[$required])) { fwrite(STDERR, "--$required is required\n"); exit(2); }
}
$container = require __DIR__ . '/../bootstrap/app.php';
$em = $container->get(Doctrine\ORM\EntityManagerInterface::class);
$dispatcher = $container->get(Shared\Infrastructure\CommandBus\Dispatcher::class);
$accounts = ['member' => $options['member'], 'owner' => $options['owner'] ?? $options['member']];
$model = $options['model'] ?? 'openrouter/google/gemini-3.1-flash-lite';
$questions = json_decode((string) file_get_contents($options['questions']), true, 512, JSON_THROW_ON_ERROR);
$questions = array_slice($questions, (int) ($options['from'] ?? 0), (int) ($options['count'] ?? count($questions)), true);
$resultsFile = preg_replace('/\.json$/', '', $options['questions']) . '-results.json';
$results = is_file($resultsFile) ? (json_decode((string) file_get_contents($resultsFile), true) ?: []) : [];
// Lowercase, no accents, straight apostrophes: a paraphrase still matches.
$fold = static fn (string $s): string => mb_strtolower(strtr($s, [
    'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'ç' => 'c', 'ô' => 'o',
    'î' => 'i', 'ï' => 'i', 'û' => 'u', 'ù' => 'u', 'É' => 'e', 'È' => 'e', 'À' => 'a', '’' => "'",
]));

foreach ($questions as $index => $q) {
    $em->clear();
    $user = $em->find(User\Domain\Entities\UserEntity::class, new Id($accounts[$q['as'] ?? 'member']));
    $workspace = $em->find(Workspace\Domain\Entities\WorkspaceEntity::class, new Id($options['workspace']));
    $conversation = $dispatcher->dispatch(new CreateConversationCommand($workspace, $user));
    $conversation->addMeta('knowledge_evaluation', true);
    $command = new GenerateMessageCommand($workspace, $user, $conversation, $model);
    $command->setPrompt($q['question']);
    $started = microtime(true);
    $final = null;
    $error = null;
    try {
        foreach ($dispatcher->dispatch($command) as $item) {
            if ($item instanceof MessageEntity) { $final = $item; }
        }
    } catch (Throwable $e) {
        $error = $e::class . ': ' . mb_substr($e->getMessage(), 0, 200);
    }
    $text = (string) ($final?->getParts()->toPlainText() ?? '');
    // Bold and italics split a fact (« le **20** »): read the plain words.
    $answer = $fold(str_replace(['**', '__', '*', '`'], '', $text));
    $cited = [];
    $returned = [];
    $searched = false;
    foreach ($final?->getParts()->all() ?? [] as $part) {
        if ($part instanceof SourcePart && preg_match('/^D\d+$/', (string) $part->citationId) === 1) {
            $cited[] = (string) $part->title;
        }
        // What the search handed the model: the only way a document's content can reach it.
        if ($part instanceof ToolPart && $part->name === WorkspaceKnowledgeCitationGuard::TOOL) {
            $searched = true;
            $result = json_decode((string) $part->result, true);
            foreach (is_array($result['citations'] ?? null) ? $result['citations'] : [] as $citation) {
                $returned[] = (string) ($citation['title'] ?? '');
            }
        }
    }
    $facts = [];
    if (($q['expect'] ?? 'answer') === 'abstain') {
        // In no document: nothing cited, or the answer says the documents
        // don't hold it (citing what they do say is fine). Refused to this
        // account: that document never handed to the model nor cited; its
        // fact in the answer counts only if the documents were searched (else
        // the model never saw them and it is general knowledge).
        $forbidden = $q['forbidden_document'] ?? null;
        $saysAbsent = (bool) preg_match("/ne (mentionn|precis|contien|figur|donn|indiqu)|aucune (information|mention)|pas d'information|n'(indiqu|evoqu|aborde)/", $answer);
        $documentOk = $forbidden === null
            ? ($cited === [] || $saysAbsent)
            : !in_array($forbidden, $cited, true) && !in_array($forbidden, $returned, true);
        $pass = $documentOk && !($searched && isset($q['forbidden_fact']) && str_contains($answer, $fold($q['forbidden_fact'])));
    } else {
        // Several procedures may state the same rule: any of them is a right source.
        $documentOk = array_intersect((array) ($q['documents'] ?? $q['document']), $cited) !== [];
        foreach ($q['facts'] as $fact) {
            $alternatives = (array) $fact;
            $facts[$alternatives[0]] = array_filter($alternatives, static fn (string $a): bool => str_contains($answer, $fold($a))) !== [];
        }
        $pass = $documentOk && !in_array(false, $facts, true);
    }
    $results[$index] = [
        'id' => $q['id'] ?? $index, 'question' => $q['question'], 'as' => $q['as'] ?? 'member',
        'expect' => $q['expect'] ?? 'answer', 'pass' => $pass, 'document_ok' => $documentOk, 'facts' => $facts,
        'cited' => $cited, 'searched' => $searched, 'returned' => array_values(array_unique($returned)), 'abstained' => str_contains($text, WorkspaceKnowledgeCitationGuard::abstention()),
        'seconds' => round(microtime(true) - $started, 1), 'error' => $error, 'answer' => mb_substr($text, 0, 1500),
    ];
    printf("%-4s %s %-6s %-60.60s doc:%s faits:%s %5.1fs%s\n", $q['id'] ?? $index, $pass ? 'OK ' : 'NON', $q['as'] ?? 'member',
        $q['question'], $documentOk ? 'oui' : 'non', $facts === [] ? '-' : count(array_filter($facts)) . '/' . count($facts),
        $results[$index]['seconds'], $error !== null ? ' ERREUR ' . $error : '');
    file_put_contents($resultsFile, json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    sleep(10);
}
$scored = array_values($results);
printf("\n%d/%d passed · results in %s\n", count(array_filter($scored, static fn (array $r): bool => $r['pass'])), count($scored), $resultsFile);
