<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Exceptions\ContentRefusedException;
use Ai\Infrastructure\Services\OpenAi\Client as OpenAiClient;
use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Throwable;

/**
 * The platform's content rules, checked before any provider sees a request
 * (g02, 28/09): OpenAI's moderation (free) reads the text of every chat message,
 * image, video, voice or music request and every Agent brief. A refusal is
 * logged with its categories, never with the content.
 */
final class ContentGuard
{
    /** What is never generated here, whoever asks. */
    public const REFUSED = ['sexual/minors', 'sexual', 'hate/threatening', 'harassment/threatening', 'self-harm/instructions', 'illicit/violent', 'violence/graphic'];

    public function __construct(
        private OpenAiClient $openai,
        private SecurityAuditTrail $audit,
        #[Inject('option.openai.api_secret_key')]
        private ?string $key = null,
    ) {
    }

    /** @throws ContentRefusedException */
    public function assertAllowed(?string $text, string $surface, ?string $workspaceId = null, ?string $userId = null, ?string $model = null): void
    {
        $text = trim((string) $text);
        if ($text === '') { return; }
        if ((string) $this->key === '') {
            // ponytail: fails open without a platform OpenAI key; logged so an admin can see it.
            $this->audit->recordBestEffort('content.moderation_unavailable', 'failure', 'user', $userId, 'content', null, $workspaceId, ['surface' => $surface, 'reason' => 'no_key']);
            return;
        }
        try {
            $body = json_decode((string) $this->openai->sendRequest('POST', '/v1/moderations', ['model' => 'omni-moderation-latest', 'input' => mb_substr($text, 0, 20000)])->getBody(), true);
        } catch (Throwable $error) {
            // ponytail: a moderation outage does not stop the platform; the provider's own filters still apply.
            $this->audit->recordBestEffort('content.moderation_unavailable', 'failure', 'user', $userId, 'content', null, $workspaceId, ['surface' => $surface, 'reason' => mb_substr($error::class, 0, 100)]);
            return;
        }
        $flagged = array_keys(array_filter((array) ($body['results'][0]['categories'] ?? []), fn ($on) => $on === true));
        // A death threat at a neighbour comes back as harassment + violence, not as a threat (28/09);
        // violence alone is an action scene, so only the pair counts as one.
        if (in_array('harassment', $flagged, true) && in_array('violence', $flagged, true)) { $flagged[] = 'harassment/threatening'; }
        $refused = array_values(array_intersect($flagged, self::REFUSED));
        if ($refused === []) { return; }
        $this->audit->recordBestEffort('content.refused', 'denied', 'user', $userId, 'content', null, $workspaceId,
            ['surface' => $surface, 'model' => $model !== null ? mb_substr($model, 0, 120) : null, 'categories' => implode(',', $refused)]);
        throw new ContentRefusedException($refused);
    }
}
