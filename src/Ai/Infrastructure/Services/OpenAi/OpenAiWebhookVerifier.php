<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Presentation\Validation\StandardWebhook;
use Psr\Http\Message\ServerRequestInterface;
use stdClass;
use Throwable;

final class OpenAiWebhookVerifier
{
    private bool $webhooksEnabled;

    public function __construct(
        private OpenAiWebhookBodyReader $bodyReader,
        private OpenAiWebhookRejectionLogger $rejections,
        #[Inject('config.security.provider_webhooks_enabled')]
        mixed $webhooksEnabled = null,
        #[Inject('option.openai.webhook_secret')]
        private ?string $secret = null,
    ) {
        $this->webhooksEnabled = filter_var(
            $webhooksEnabled,
            FILTER_VALIDATE_BOOLEAN,
        );
    }

    public function verify(ServerRequestInterface $request): VerifiedOpenAiWebhook
    {
        $this->assertEnabled($request);
        $verifier = $this->createVerifier($request);
        $this->prevalidateHeaders($verifier, $request);
        $payload = $this->verifySignature(
            $verifier,
            $request,
            $this->bodyReader->read($request),
        );

        return new VerifiedOpenAiWebhook(
            $payload,
            $this->externalId($payload, $request),
            hash('sha256', trim($request->getHeaderLine('webhook-id'))),
        );
    }

    private function assertEnabled(ServerRequestInterface $request): void
    {
        if ($this->webhooksEnabled) {
            return;
        }

        $this->rejections->request($request, 'feature_disabled');
        throw new HttpException(
            'Provider webhooks are temporarily disabled.',
            StatusCode::SERVICE_UNAVAILABLE,
        );
    }

    private function createVerifier(
        ServerRequestInterface $request,
    ): StandardWebhook {
        try {
            return new StandardWebhook($this->secret);
        } catch (Throwable) {
            $this->rejections->request($request, 'configuration');
            throw new HttpException(
                'Webhook verification is temporarily unavailable.',
                StatusCode::SERVICE_UNAVAILABLE,
            );
        }
    }

    private function prevalidateHeaders(
        StandardWebhook $verifier,
        ServerRequestInterface $request,
    ): void {
        try {
            $verifier->prevalidateHeaders($request);
        } catch (Throwable) {
            $this->rejectSignature($request, 'signature_headers');
        }
    }

    private function verifySignature(
        StandardWebhook $verifier,
        ServerRequestInterface $request,
        string $contents,
    ): stdClass {
        try {
            return $verifier->verify($request, $contents);
        } catch (Throwable) {
            $this->rejectSignature($request, 'signature');
        }
    }

    private function externalId(
        stdClass $payload,
        ServerRequestInterface $request,
    ): string {
        $type = $payload->type ?? null;
        $data = $payload->data ?? null;
        $externalId = $data instanceof stdClass ? ($data->id ?? null) : null;
        if (
            is_string($type)
            && in_array($type, ['video.completed', 'video.failed'], true)
            && is_string($externalId)
            && preg_match('/\A[a-zA-Z0-9_-]{1,255}\z/D', $externalId) === 1
        ) {
            return $externalId;
        }

        $this->rejections->request($request, 'payload');
        throw new HttpException('Invalid request', StatusCode::BAD_REQUEST);
    }

    private function rejectSignature(
        ServerRequestInterface $request,
        string $reason,
    ): never {
        $this->rejections->request($request, $reason);
        throw new HttpException(
            'Invalid webhook signature.',
            StatusCode::FORBIDDEN,
        );
    }
}
