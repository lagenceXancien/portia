<?php

declare(strict_types=1);

namespace Preset\Application\Services;

use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Token;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Fills the fields of an output template that nothing else can fill.
 *
 * Until now a generated document reached its template as one block of prose:
 * whatever else the layout asked for had to have been typed into the form
 * beforehand, which is workable for an invoice and hopeless for a proposal or
 * a contract. The template's own inventory is turned into a shape the model
 * answers in, so a layout with thirty places gets thirty values read out of
 * the document that was just written.
 *
 * Nothing is asked of the model when the data already covers the template, so
 * a fully covered export costs nothing extra.
 */
class OutputTemplateFieldFiller
{
    public function __construct(
        private AiServiceFactoryInterface $factory,
        private WorkspaceModelAccessService $modelAccess,
        private EventDispatcherInterface $dispatcher,
        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
        #[Inject('option.features.titler.model')]
        private ?string $utilityModel = null,
        private ?LoggerInterface $logger = null,
        private ?\Billing\Domain\Services\WorkspaceCreditLedger $ledger = null,
    ) {
    }

    /**
     * @param array{fields: array<int,string>, collections: array<string,array<int,string>>, limits?: array<string,int>} $inventory
     * @param array{scalars: array<string,string>, collections: array<string,array<int,array<string,string>>>} $data
     * @return array{scalars: array<string,string>, collections: array<string,array<int,array<string,string>>>}
     */
    public function fill(
        WorkspaceEntity $workspace,
        array $inventory,
        array $data,
        string $documentContent,
    ): array {
        $missingFields = array_values(array_diff(
            $inventory['fields'] ?? [],
            array_keys($data['scalars'] ?? [])
        ));

        $missingCollections = [];
        foreach ($inventory['collections'] ?? [] as $collection => $columns) {
            if (($data['collections'][$collection] ?? []) === []) {
                $missingCollections[$collection] = $columns;
            }
        }

        if ($missingFields === [] && $missingCollections === []) {
            return $data;
        }

        $limits = (array) ($inventory['limits'] ?? []);
        $contexts = (array) ($inventory['contexts'] ?? []);

        // Once more when the answer is unusable: on 28/09 (t04) one call in
        // three came back that way, and the whole deck went out empty.
        $instruction = $this->instruction($missingFields, $missingCollections, $documentContent, $limits, $contexts);
        $answer = $this->ask($workspace, $instruction) ?? $this->ask($workspace, $instruction);

        if ($answer === null) {
            return $data;
        }

        $data = $this->merge($data, $answer, $missingFields, $missingCollections);

        // 28/09 (t04): asked 198 places at once, a model left a quarter of them
        // empty although the document had the answer. Once more, just those.
        $stillMissing = array_values(array_filter($missingFields, fn (string $name): bool => ($data['scalars'][$name] ?? '') === ''));
        if ($stillMissing !== [] && count($stillMissing) < count($missingFields)) {
            $again = $this->ask($workspace, $this->instruction($stillMissing, [], $documentContent, array_intersect_key($limits, array_flip($stillMissing)), $contexts));
            if ($again !== null) { $data = $this->merge($data, $again, $stillMissing, []); }
        }

        $data = $this->unrepeat($data, $missingFields, $contexts);

        // Up to three times: a rewrite still too long (« LinkedIn, FB, WA » for
        // 15) gets another go before the filter cuts it. Each pass asks only for
        // what still overflows, and none is asked once everything fits.
        for ($pass = 0; $pass < 3; $pass++) {
            $data = $this->shorten($workspace, $data, $missingFields, $limits, $contexts);
        }

        // What still overflows loses its last words rather than getting « … ».
        foreach ($missingFields as $name) {
            if (isset($limits[$name], $data['scalars'][$name])) {
                $data['scalars'][$name] = self::fit($data['scalars'][$name], (int) $limits[$name]);
            }
        }

        return $data;
    }

    /**
     * The whole words that fit, never ending on « de », « et », a comma…
     * A value with no space to cut at is left to the template's filter.
     */
    public static function fit(string $value, int $max): string
    {
        if ($max <= 0 || mb_strlen($value) <= $max) {
            return $value;
        }

        $cut = preg_replace('/\s+\S*$/u', '', mb_substr($value, 0, $max + 1)) ?? '';
        do {
            $before = $cut;
            $cut = preg_replace('/(?:[\s,;:&\/(–-]+|\s+(?:de|du|des|d[’\']|et|ou|à|au|aux|la|le|les|l[’\']|un|une|avec|pour|sur|en|par|dans|of|and|the|to|with|for))$/iu', '', $cut) ?? $cut;
        } while ($cut !== $before);

        return $cut !== '' && mb_strlen($cut) <= $max ? $cut : $value;
    }

    /**
     * « Lien : ${lien} » filled with « Lien : https://… » prints the label twice
     * (t04, 28/09): the words the layout already writes before a value are
     * taken off it.
     *
     * @param array<int,string> $filled
     * @param array<string,string> $contexts
     */
    private function unrepeat(array $data, array $filled, array $contexts): array
    {
        foreach ($filled as $name) {
            $value = $data['scalars'][$name] ?? '';
            $before = trim(strstr($contexts[$name] ?? '', '${' . $name . '}', true) ?: '');
            if ($before !== '' && $value !== '' && mb_stripos($value, $before) === 0) {
                $data['scalars'][$name] = trim(mb_substr($value, mb_strlen($before)));
            }
        }

        return $data;
    }

    /**
     * A value longer than its slot is rewritten shorter, in whole words, rather
     * than cut mid-word with « … » by the max filter (28/09, t04: « Instagram/TikT… »).
     * The filter still cuts whatever remains too long.
     *
     * @param array<int,string> $filled only what this filler wrote; the person's answers are never rewritten
     * @param array<string,int> $limits
     * @param array<string,string> $contexts
     */
    private function shorten(WorkspaceEntity $workspace, array $data, array $filled, array $limits, array $contexts): array
    {
        $long = [];
        foreach ($filled as $name) {
            $value = $data['scalars'][$name] ?? '';
            if (isset($limits[$name]) && $value !== '' && mb_strlen($value) > (int) $limits[$name]) {
                // Models count characters badly; the number to drop helps them land under.
                $long[$name] = ['text' => $value, 'length' => mb_strlen($value), 'max' => (int) $limits[$name], 'remove_at_least' => mb_strlen($value) - (int) $limits[$name]]
                    + (isset($contexts[$name]) ? ['sentence' => $contexts[$name]] : []);
            }
        }
        if ($long === []) {
            return $data;
        }
        $answer = $this->ask($workspace, "Rewrite each value so that it fits its maximum number of characters. Keep the meaning and the language,\n"
            . "write whole words (drop details, never cut a word), no ellipsis; only abbreviations everyone knows (IG, KPI, S1), otherwise drop words. When a value comes\n"
            . "with the sentence it is printed in, it must still read correctly there, articles and agreement included.\n"
            . "Return one JSON object and nothing else: { \"fields\": { \"name\": \"shorter value\" } }.\n\nValues:\n"
            . json_encode($long, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        foreach ((array) ($answer['fields'] ?? []) as $name => $value) {
            $value = $this->text($value);
            // Shorter is kept even when still too long: the next pass starts
            // from it, one character off rather than from the start (t04, 28/09).
            if (isset($long[$name]) && $value !== '' && mb_strlen($value) < $long[$name]['length']) {
                $data['scalars'][$name] = $value;
            }
        }
        return $data;
    }

    /**
     * @param array<int,string> $fields
     * @param array<string,array<int,string>> $collections
     * @param array<string,int> $limits the room a slot has, in characters
     * @param array<string,string> $contexts the sentence of the layout a value is printed in
     */
    private function instruction(
        array $fields,
        array $collections,
        string $documentContent,
        array $limits = [],
        array $contexts = [],
    ): string {
        $shape = [];

        if ($fields !== []) {
            $shape[] = '"fields": { '
                . implode(', ', array_map(
                    static fn(string $name): string => sprintf('"%s": "…"', $name),
                    $fields
                ))
                . ' }';
        }

        foreach ($collections as $collection => $columns) {
            $row = implode(', ', array_map(
                static fn(string $column): string => sprintf('"%s": "…"', $column),
                $columns
            ));
            $shape[] = sprintf('"collections": { "%s": [ { %s } ] }', $collection, $row);
        }

        $shapeText = '{ ' . implode(', ', $shape) . ' }';

        // A slide slot fits a few words; the layout says how many characters.
        $room = [];
        foreach ($limits as $name => $limit) {
            $room[] = sprintf('%s: %d', $name, $limit);
        }

        $roomText = $room === []
            ? ''
            : "- These values must fit the room their slot has. Never exceed these character\n"
                . "  counts; rephrase shorter instead of cutting: " . implode(', ', $room) . "\n";

        // « ${marque} SOUHAITE ${ambition} »: without the sentence, a model
        // writes a noun where a verb is awaited (t04, 28/09).
        $sentences = [];
        foreach ($fields as $name) {
            if (isset($contexts[$name])) {
                $sentences[] = sprintf('  %s: « %s »', $name, $contexts[$name]);
            }
        }

        $sentenceText = $sentences === []
            ? ''
            : "- These values are printed inside a sentence of the layout. Write each so the\n"
                . "  whole sentence reads correctly (grammar, articles, agreement). A value\n"
                . "  replaces its own \${name} only: never repeat the words around it. Short on\n"
                . "  room, say less rather than drop articles (« devenir la référence du bissap »,\n"
                . "  not « devenir référence boisson artisanale »).\n"
                . implode("\n", $sentences) . "\n";

        return <<<PROMPT
You are filling the placeholders of a business document layout from a document
that has just been written.

Return one JSON object and nothing else, shaped exactly like this:
{$shapeText}

Rules:
- Return raw JSON. No markdown, no code fences, no commentary.
- Every value is a string. Never nest objects inside a value.
- Write in the same language as the document below.
- Take every value from the document. Do not invent facts it does not contain.
- When the document says nothing about a placeholder, return an empty string
  for it rather than guessing or writing "unknown".
- Keep each value short and ready to print in a layout: a name, a date, an
  amount, a single sentence. The long prose already has its own place.
{$roomText}{$sentenceText}- For a repeated list, return one entry per real item found in the document,
  and an empty array when there are none.

Document:
{$documentContent}
PROMPT;
    }

    /**
     * @return null|array<string,mixed>
     */
    private function ask(WorkspaceEntity $workspace, string $prompt): ?array
    {
        $model = $this->resolveModel($workspace);
        if ($model === null) {
            return null;
        }

        try {
            $service = $this->factory->create(CompletionServiceInterface::class, $model);
            $generator = $service->generateCompletion($model, [
                'prompt' => $prompt,
                // The answer is a set of facts read out of the document, not a
                // piece of writing; invention is the failure mode here.
                'temperature' => 0.1,
                // Seconds. About 20 are needed; a stalled call is dropped and
                // asked again rather than holding the export for 10 minutes.
                'timeout' => 120,
            ]);

            $content = '';
            foreach ($generator as $chunk) {
                if ($chunk instanceof TextDeltaPart) {
                    $content .= $chunk->delta;
                } elseif ($chunk instanceof Chunk && $chunk->data instanceof Token) {
                    $content .= (string) $chunk->data;
                }
            }

            /** @var CreditCount $cost */
            $cost = $generator->getReturn();
            // Sous le verrou de l'espace : deux débits simultanés ne s'écrasent plus (C2-31).
            $debit = fn () => $workspace->deductCredit($cost, $this->negativeBalance);
            $this->ledger === null ? $debit() : $this->ledger->apply($workspace, $debit);
            $this->dispatcher->dispatch(new CreditUsageEvent($workspace, $cost));
        } catch (Throwable $error) {
            // The document exists and was paid for. A layout that comes out
            // with empty places beats an export that fails.
            $this->logger?->warning('Output template fields could not be read: {error}', [
                'error' => $error->getMessage(),
                'model' => $model->value,
            ]);

            return null;
        }

        $decoded = $this->decode($content);
        if ($decoded === null) {
            $this->logger?->warning('Output template fields came back unreadable.', [
                'model' => $model->value,
                'length' => strlen($content),
                'end' => mb_substr($content, -300),
            ]);
        }

        return $decoded;
    }

    /**
     * @return null|array<string,mixed>
     */
    private function decode(string $content): ?array
    {
        $start = strpos($content, '{');
        $end = strrpos($content, '}');

        if ($start === false || $end === false || $end < $start) {
            return null;
        }

        // A model answering 200 places sometimes drops the last closing brace
        // (t04, 28/09: one answer in three, the whole deck came out empty).
        $json = substr($content, $start, $end - $start + 1);
        foreach (['', '}', '}}'] as $closing) {
            $decoded = json_decode($json . $closing, true);
            if (is_array($decoded)) {
                // Places answered flat, without the "fields" wrapper, are still places.
                return isset($decoded['fields']) || isset($decoded['collections'])
                    ? $decoded
                    : ['fields' => $decoded];
            }
        }

        return null;
    }

    /**
     * Only what was asked for is taken back, so a model that answers with
     * extra keys cannot overwrite a value the person typed themselves.
     *
     * @param array{scalars: array<string,string>, collections: array<string,array<int,array<string,string>>>} $data
     * @param array<string,mixed> $answer
     * @param array<int,string> $missingFields
     * @param array<string,array<int,string>> $missingCollections
     * @return array{scalars: array<string,string>, collections: array<string,array<int,array<string,string>>>}
     */
    private function merge(
        array $data,
        array $answer,
        array $missingFields,
        array $missingCollections,
    ): array {
        $fields = is_array($answer['fields'] ?? null) ? $answer['fields'] : [];

        foreach ($missingFields as $name) {
            $value = $this->text($fields[$name] ?? null);

            if ($value !== '') {
                $data['scalars'][$name] = $value;
            }
        }

        $collections = is_array($answer['collections'] ?? null) ? $answer['collections'] : [];

        foreach ($missingCollections as $collection => $columns) {
            $rows = is_array($collections[$collection] ?? null) ? $collections[$collection] : [];
            $normalized = [];

            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $entry = [];
                foreach ($columns as $column) {
                    $entry[$column] = $this->text($row[$column] ?? null);
                }

                if (implode('', $entry) !== '') {
                    $normalized[] = $entry;
                }
            }

            if ($normalized !== []) {
                $data['collections'][$collection] = $normalized;
            }
        }

        return $data;
    }

    private function resolveModel(WorkspaceEntity $workspace): ?Model
    {
        $preferredKey = $this->utilityModel;

        if ($preferredKey && $this->modelAccess->isAccessible($workspace, $preferredKey, 'llm')) {
            return new Model($preferredKey);
        }

        $keys = $this->modelAccess->getAccessibleKeys($workspace, 'llm');

        return $keys !== [] ? new Model($keys[0]) : null;
    }

    private function text(mixed $value): string
    {
        if (!is_scalar($value) && !($value instanceof \Stringable)) {
            return '';
        }

        return trim((string) $value);
    }
}
