<?php
declare(strict_types=1);
namespace AgentWork\Application\Provider;
use AgentWork\Domain\Provider;
use AgentWork\Infrastructure\OpenAi\SessionProvider as OpenAi;
use AgentWork\Infrastructure\Anthropic\SessionProvider as Anthropic;
final class ProviderRegistry
{
    public function __construct(private OpenAi $openai, private Anthropic $anthropic) {}
    public function forMission(array $mission): SessionProviderInterface
    {
        return Provider::mission($mission) === Provider::ANTHROPIC ? $this->anthropic : $this->openai;
    }
}
