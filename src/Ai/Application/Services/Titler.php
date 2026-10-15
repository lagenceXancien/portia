<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Completion\TextCompletionServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Infrastructure\Utils\TextProcessor;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Locale;
use Symfony\Component\Intl\Languages;
use User\Domain\ValueObjects\Language;

/**
 * Names a library item from its content.
 *
 * All of this used to be a TitleServiceInterface implemented once per
 * provider, which meant the same thirty lines -- sanitise, build the
 * instruction, trim the answer to one line -- were copied six times over
 * without a word of it being provider-specific. There is one copy now, and
 * the providers are left doing the only thing they differ at: talking to
 * their vendor, through TextCompletionServiceInterface.
 *
 * The model is one installation-wide option too. It used to be per plan,
 * which had every calling handler repeat the same subscription-or-default
 * lookup twice over.
 */
class Titler
{
    /**
     * Enough for a title in any script; short enough that a model which
     * ignores the "single title only" instruction gets cut off rather than
     * billed for an essay.
     */
    private const MAX_TOKENS = 100;

    /** Used until an operator picks one on the Utilities settings page. */
    private const DEFAULT_MODEL = 'openrouter/openai/gpt-6-luna';

    public function __construct(
        private AiServiceFactoryInterface $factory,

        #[Inject('option.features.titler.model')]
        private string $model = self::DEFAULT_MODEL,

        #[Inject('option.billing.charge_for_titles')]
        private bool $chargeForTitles = true,
    ) {}

    /**
     * @param Content $content The content to name
     * @param null|Language $fallback The user's language. Used only when the
     *                                content is too short to identify a
     *                                language from -- the content's own
     *                                language always wins, because the title
     *                                labels the content, not the reader.
     * @return TitleResult
     */
    public function generate(
        Content $content,
        ?Language $fallback = null,
    ): TitleResult {
        $words = TextProcessor::sanitize($content);

        if (empty($words)) {
            return new TitleResult(new Title(), new CreditCount(0));
        }

        $model = $this->getModel();

        /** @var TextCompletionServiceInterface $service */
        $service = $this->factory->create(
            TextCompletionServiceInterface::class,
            $model
        );

        $resp = $service->complete(
            $model,
            TextProcessor::getSystemMessage($this->resolveLanguageName($fallback)),
            TextProcessor::getUserMessage($words),
            self::MAX_TOKENS
        );

        // complete() already zeroes the cost for bring-your-own-key
        // workspaces; this switch is the operator's separate choice not to
        // bill for titling at all.
        $cost = $this->chargeForTitles ? $resp->cost : new CreditCount(0);

        // Models like to explain themselves, or wrap the answer in quotes.
        // Take the first line and strip them.
        $title = explode("\n", trim($resp->text))[0];
        $title = trim($title, ' "');

        return new TitleResult(new Title($title ?: null), $cost);
    }

    /** The model titles are generated with, for callers that reserve credits first. */
    public function getModel(): Model
    {
        return new Model($this->model ?: self::DEFAULT_MODEL);
    }

    /**
     * Turn a locale code into a name a model will actually recognise --
     * "Azerbaijani" rather than "az-AZ".
     */
    private function resolveLanguageName(?Language $language): ?string
    {
        if (!$language) {
            return null;
        }

        $code = Locale::getPrimaryLanguage($language->value);

        if (!$code || !Languages::exists($code)) {
            return null;
        }

        return Languages::getName($code, 'en');
    }
}
