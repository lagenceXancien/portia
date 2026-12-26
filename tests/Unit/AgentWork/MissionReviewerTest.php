<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionApprovalReviewer;
use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\AiServiceInterface;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;

final class MissionReviewerTest extends TestCase
{
    /** On the trial of 25/12 the only model it knew was switched off: no document was read again, and nobody knew. */
    public function testAReviewTakesTheFirstModelSwitchedOnAndSaysWhatIsWrong(): void
    {
        $mission = ['payload' => ['prompt' => 'Un devis : 3 × 100.', 'configuration' => ['profile' => []]]];
        $reviewer = new MissionApprovalReviewer($this->models(['claude-sonnet-5-5']));

        $read = $reviewer->proofread($mission, 'Voici le devis.', ['Devis.docx' => 'Total : 200']);

        self::assertSame(['Total : 300 attendu.'], $read['errors']);
        self::assertSame(2.0, $read['credits']);
        self::assertSame('claude-sonnet-5-5', $this->asked);

        $none = new MissionApprovalReviewer($this->models([]));
        $log = ini_set('error_log', (string) tempnam(sys_get_temp_dir(), 'review'));
        try {
            self::assertSame(['errors' => [], 'credits' => 0.0], $none->proofread($mission, '', ['a' => 'b']));
            self::assertFalse($none->review($mission, [], 'send_mail', [])['allowed']);
            self::assertStringContainsString('mission_review_failed', (string) file_get_contents(ini_get('error_log')));
        } finally {
            unlink((string) ini_get('error_log'));
            ini_set('error_log', (string) $log);
        }
    }

    /** @dataProvider verdicts */
    public function testOnlyAReadableYesLetsAnActionGo(string $said, bool $allowed): void
    {
        $mission = ['payload' => ['prompt' => 'Un devis.', 'configuration' => ['profile' => []]]];
        $this->answer = $said;
        $read = (new MissionApprovalReviewer($this->models(['claude-sonnet-5-5'])))->review($mission, [], 'send_mail', []);
        self::assertSame($allowed, $read['allowed']);
    }

    public static function verdicts(): array
    {
        return [
            'yes' => ['{"decision":"allow","reason":"Demandé."}', true],
            'between fences' => ["```json\n{\"decision\":\"allow\",\"reason\":\"Demandé.\"}\n```", true],
            'no' => ['{"decision":"refuse","reason":"Je ne peux pas allow ceci."}', false],
            'words' => ['This is not allowed.', false],
            'nothing' => ['', false],
        ];
    }

    private string $asked = '';
    private string $answer = 'Voici : {"errors":["Total : 300 attendu."]}';

    private function models(array $on): AiServiceFactoryInterface
    {
        $service = $this->createMock(CompletionServiceInterface::class);
        $service->method('generateCompletion')->willReturnCallback(function (Model $model): \Generator {
            $this->asked = $model->value;
            yield new TextDeltaPart($this->answer);

            return new CreditCount(2);
        });
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturnCallback(
            static fn (string $name, Model $model): AiServiceInterface => in_array($model->value, $on, true)
                ? $service : throw new \RuntimeException('No service found'),
        );

        return $factory;
    }
}
