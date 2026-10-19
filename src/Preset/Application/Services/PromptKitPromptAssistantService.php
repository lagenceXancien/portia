<?php

declare(strict_types=1);

namespace Preset\Application\Services;

use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Token;
use Billing\Domain\Events\CreditUsageEvent;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class PromptKitPromptAssistantService
{
    public function __construct(
        private AiServiceFactoryInterface $factory,
        private WorkspaceModelAccessService $modelAccess,
        private EventDispatcherInterface $dispatcher,
        #[Inject('option.billing.negative_balance_enabled')]
        private bool $negativeBalance = false,
        #[Inject('option.features.titler.model')]
        private ?string $utilityModel = null,
        private ?\Billing\Domain\Services\WorkspaceCreditLedger $ledger = null,
    ) {
    }

    public function generatePromptFromIdea(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $idea,
    ): string {
        return $this->generateDraftFromIdea($workspace, $user, $idea)['prompt'];
    }

    /**
     * @param array<string,mixed> $guidedContext
     * @return array{title:string,description:string,prompt:string}
     */
    public function generateDraftFromIdea(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $idea,
        array $guidedContext = [],
    ): array {
        if (
            !is_null($workspace->getTotalCreditCount()->value)
            && (float) $workspace->getTotalCreditCount()->value <= 0
        ) {
            throw new InsufficientCreditsException();
        }

        $model = $this->resolveModel($workspace);
        $service = $this->factory->create(
            CompletionServiceInterface::class,
            $model
        );

        $generator = $service->generateCompletion($model, [
            'prompt' => $this->buildInstruction($idea, $guidedContext),
            'temperature' => 0.7,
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

        return $this->parseDraft($content, $idea, $guidedContext);
    }

    private function resolveModel(WorkspaceEntity $workspace): Model
    {
        $preferredKey = $this->utilityModel;

        if ($preferredKey && $this->modelAccess->isAccessible($workspace, $preferredKey, 'llm')) {
            return new Model($preferredKey);
        }

        $keys = $this->modelAccess->getAccessibleKeys($workspace, 'llm');
        if ($keys !== []) {
            return new Model($keys[0]);
        }

        throw new \RuntimeException(
            __('No AI model is available in this workspace right now.')
        );
    }

    /**
     * @param array<string,mixed> $guidedContext
     */
    private function buildInstruction(string $idea, array $guidedContext = []): string
    {
        $idea = trim($idea);
        $guidedContextBlock = $this->formatGuidedContext($guidedContext);

        return <<<PROMPT
You are helping a user turn a rough idea into a reusable PromptKit template draft.

Return exactly these three XML-style blocks and nothing else:
<TITLE>short template title</TITLE>
<DESCRIPTION>one short plain-text description</DESCRIPTION>
<PROMPT>final prompt template</PROMPT>

Formatting rules:
- Return plain text only inside each block.
- Do not return markdown fences.
- Do not explain your choices.
- Do not return JSON.
- Do not prefix the answer with extra text.
- Do not use markdown headings.
- Do not use markdown bullet lists.
- Do not use numbered markdown lists.
- Do not use bold, italics, code spans, or tables.
- Do not wrap the prompt in quotes.

Rules:
- Keep the same language as the user's idea.
- The TITLE must be concise, clear, and ready to use as a PromptKit template title.
- The DESCRIPTION must be one short sentence that explains what the template does.
- If the user already wrote a usable prompt, improve it instead of rewriting everything.
- Preserve any useful placeholders already present.
- Introduce only placeholders that are genuinely reusable by the user later.
- Prefer a small set of useful placeholders, usually between 2 and 6.
- Use short snake_case placeholder names such as topic, audience, offer, tone_of_voice.
- Prefer the PromptKit field syntax when it helps the user configure the model later:
  - Simple field: { topic | label:Topic | placeholder:What is the topic? }
  - Multiline field: { brief | multiline | label:Brief | placeholder:Describe the context }
  - Enum field: { audience | type:enum | label:Audience | options:General public,Founders,Experts }
  - Table field: { line_items | type:table | label:Line items | columns:description=Description;quantity=Quantity;unit_price=Unit price }
- Use { language } and { tone } only when they are genuinely useful for the result.
- Do not invent unsupported control structures such as if/else, loops, or JSON schemas.
- Use type:table only when the user really needs repeatable rows such as invoice lines, contract items, or repeated entries.
- When using type:table, keep the column list short, explicit, and business-friendly.
- Make the task explicit, concrete, and outcome-oriented.
- State any important constraints such as tone, audience, output length, format, or forbidden elements when they are implied by the idea.
- Structure the prompt so it is easy for an AI model to follow, but keep it practical and concise.
- When the idea is still vague, turn it into the most reusable version possible for a business user.
- The final result should be ready to paste into the Prompt field of a PromptKit template.
- If guided context is provided, use it to infer the title, description, reusable variables, audience, and format.
- If guided context lists reusable parts, prefer variables for those parts and avoid adding unnecessary ones.

User idea:
{$idea}
{$guidedContextBlock}
PROMPT;
    }

    /**
     * @param array<string,mixed> $guidedContext
     * @return array{title:string,description:string,prompt:string}
     */
    private function parseDraft(
        string $content,
        string $idea,
        array $guidedContext = [],
    ): array {
        $title = $this->cleanShortText($this->extractTaggedBlock($content, 'TITLE'));
        $description = $this->cleanShortText($this->extractTaggedBlock($content, 'DESCRIPTION'));
        $promptBlock = $this->extractTaggedBlock($content, 'PROMPT');
        $prompt = $this->cleanOutput($promptBlock ?: $content);

        if ($title === '') {
            $title = $this->buildFallbackTitle($guidedContext, $idea);
        }

        if ($description === '') {
            $description = $this->buildFallbackDescription($guidedContext, $idea);
        }

        return [
            'title' => $title,
            'description' => $description,
            'prompt' => $prompt,
        ];
    }

    private function cleanOutput(string $content): string
    {
        $content = trim($content);

        if (preg_match('/```(?:[\w-]+)?\s*(.*?)```/s', $content, $matches)) {
            $content = trim($matches[1]);
        }

        $prefixes = [
            'Voici votre prompt :',
            'Voici le prompt :',
            'Prompt :',
            'Prompt template:',
            'Here is your prompt:',
            'Here is the prompt:',
        ];

        foreach ($prefixes as $prefix) {
            if (str_starts_with(mb_strtolower($content), mb_strtolower($prefix))) {
                $content = trim(mb_substr($content, mb_strlen($prefix)));
                break;
            }
        }

        $content = preg_replace('/^\s*#{1,6}\s*/m', '', $content) ?? $content;
        $content = preg_replace('/^\s*[-*+]\s+/m', '', $content) ?? $content;
        $content = preg_replace('/^\s*\d+\.\s+/m', '', $content) ?? $content;
        $content = str_replace(['**', '__', '`'], '', $content);

        return trim($content);
    }

    private function extractTaggedBlock(string $content, string $tag): string
    {
        $pattern = sprintf('/<%1$s>\s*(.*?)\s*<\/%1$s>/si', preg_quote($tag, '/'));
        if (!preg_match($pattern, $content, $matches)) {
            return '';
        }

        return trim((string) ($matches[1] ?? ''));
    }

    private function cleanShortText(string $content): string
    {
        $content = trim($content);
        if ($content === '') {
            return '';
        }

        $content = strip_tags($content);
        $content = str_replace(["\r\n", "\r", "\n"], ' ', $content);
        $content = preg_replace('/\s+/', ' ', $content) ?? $content;
        $content = str_replace(['**', '__', '`'], '', $content);

        return trim($content);
    }

    /**
     * @param array<string,mixed> $guidedContext
     */
    private function formatGuidedContext(array $guidedContext): string
    {
        $lines = [];

        $singleValueFields = [
            'objective' => 'Objective type',
            'result' => 'Desired final result',
            'audience' => 'Audience',
            'format' => 'Preferred format',
            'extra' => 'Additional context',
            'existing_draft' => 'Existing draft to improve',
        ];

        foreach ($singleValueFields as $key => $label) {
            $value = $this->normalizeGuidedText($guidedContext[$key] ?? null);
            if ($value !== '') {
                $lines[] = sprintf('- %s: %s', $label, $value);
            }
        }

        $listValueFields = [
            'reusable_parts' => 'Reusable parts',
            'constraints' => 'Constraints',
        ];

        foreach ($listValueFields as $key => $label) {
            $values = $this->normalizeGuidedList($guidedContext[$key] ?? null);
            if ($values !== []) {
                $lines[] = sprintf('- %s: %s', $label, implode(', ', $values));
            }
        }

        $block = $lines === []
            ? ''
            : "\n\nGuided context:\n" . implode("\n", $lines);

        return $block . $this->formatTemplateVariables($guidedContext['template_variables'] ?? null);
    }

    /**
     * The variables of the files the result will be exported into. Each one is
     * filled from the field of the same name, so these names are not the
     * model's to choose: a renamed field leaves its slot in the file empty.
     */
    private function formatTemplateVariables(mixed $variables): string
    {
        if (!is_array($variables)) {
            return '';
        }

        $isName = static fn(string $name): bool
            => (bool) preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $name);

        $lines = [];
        foreach ($variables as $variable) {
            $variable = (array) $variable;
            $name = (string) ($variable['name'] ?? '');

            // Filled by every export on its own; nothing to ask the user for.
            if (!$isName($name) || in_array($name, OutputTemplateDataBuilder::SYSTEM_FIELDS, true)) {
                continue;
            }

            $columns = array_values(array_filter(
                array_map('strval', (array) ($variable['columns'] ?? [])),
                $isName
            ));

            $lines[$name] = $columns === []
                ? sprintf('- %s', $name)
                : sprintf('- %s (table with columns: %s)', $name, implode(', ', $columns));
        }

        if ($lines === []) {
            return '';
        }

        // A layout can hold hundreds of places. Those the form does not fill
        // are read out of the generated document at export, so the prompt
        // asks only for what the user alone knows and has the document cover
        // the rest.
        return "\n\nOutput template variables:\n"
            . "The result will be exported into a file filled from values with exactly these names. "
            . "Turn into PromptKit fields only the variables the user alone can provide (such as a brand, "
            . "a client, a date or a budget), using the name verbatim and a label in the language of the "
            . "user's idea; a variable listed with columns becomes a type:table field with exactly those columns. "
            . "Every other variable is read out of the generated document when it is exported, so the prompt "
            . "must require the document to cover each of them explicitly, in the order of the file. "
            . "Describe those in plain words and never write them inside { }: anything in braces becomes a "
            . "question the user has to answer, and they are not the user's to answer.\n"
            . implode("\n", $lines);
    }

    private function normalizeGuidedText(mixed $value): string
    {
        if (!is_scalar($value) && !($value instanceof \Stringable)) {
            return '';
        }

        $value = trim((string) $value);
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return trim($value);
    }

    /**
     * @return array<int,string>
     */
    private function normalizeGuidedList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $items = [];
        foreach ($value as $item) {
            $normalized = $this->normalizeGuidedText($item);
            if ($normalized !== '') {
                $items[] = $normalized;
            }
        }

        return array_values(array_unique($items));
    }

    /**
     * @param array<string,mixed> $guidedContext
     */
    private function buildFallbackTitle(array $guidedContext, string $idea): string
    {
        $source = $this->normalizeGuidedText($guidedContext['result'] ?? null)
            ?: $this->normalizeGuidedText($guidedContext['objective'] ?? null)
            ?: trim($idea);

        $source = preg_replace('/\s+/', ' ', $source) ?? $source;
        $source = trim($source);

        if ($source === '') {
            return 'PromptKit Template';
        }

        return mb_substr($source, 0, 80);
    }

    /**
     * @param array<string,mixed> $guidedContext
     */
    private function buildFallbackDescription(array $guidedContext, string $idea): string
    {
        $parts = [];

        $result = $this->normalizeGuidedText($guidedContext['result'] ?? null);
        $audience = $this->normalizeGuidedText($guidedContext['audience'] ?? null);

        if ($result !== '') {
            $parts[] = $result;
        }

        if ($audience !== '') {
            $parts[] = $audience;
        }

        $fallback = $parts !== []
            ? implode(' — ', $parts)
            : trim($idea);

        $fallback = preg_replace('/\s+/', ' ', $fallback) ?? $fallback;
        return mb_substr(trim($fallback), 0, 160);
    }
}
