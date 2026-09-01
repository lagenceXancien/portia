<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\ValueObjects\ReasoningProfile;
use PHPUnit\Framework\TestCase;

final class ReasoningProfileTest extends TestCase
{
    public function testLegacyAlwaysOnProfileRemainsSupported(): void
    {
        self::assertTrue(ReasoningProfile::normalize(true));
    }

    public function testOptionalAndIntrinsicProfilesDoNotKeepEffortOptions(): void
    {
        self::assertSame(
            ['mode' => 'optional'],
            ReasoningProfile::normalize([
                'mode' => 'optional',
                'effort' => ['options' => ['high']],
            ])
        );
        self::assertSame(
            ['mode' => 'intrinsic'],
            ReasoningProfile::normalize(['mode' => 'intrinsic'])
        );
    }

    public function testEffortProfilesAreFilteredDeduplicatedAndOrdered(): void
    {
        self::assertSame(
            [
                'mode' => 'extended',
                'effort' => [
                    'options' => ['minimal', 'low', 'high', 'max'],
                ],
            ],
            ReasoningProfile::normalize([
                'mode' => 'extended',
                'effort' => [
                    'options' => ['max', 'high', 'invalid', 'low', 'high', 'minimal'],
                ],
            ])
        );
    }

    /**
     * @dataProvider invalidProfiles
     */
    public function testIncompleteProfilesAreDisabledInsteadOfLeakingToRuntime(mixed $profile): void
    {
        self::assertNull(ReasoningProfile::normalize($profile));
    }

    public function invalidProfiles(): iterable
    {
        yield 'disabled' => [null];
        yield 'legacy false' => [false];
        yield 'missing mode' => [[]];
        yield 'null mode' => [['mode' => null]];
        yield 'unknown mode' => [['mode' => 'automatic']];
        yield 'extended without effort' => [['mode' => 'extended']];
        yield 'adaptive without selected options' => [[
            'mode' => 'adaptive',
            'effort' => ['options' => []],
        ]];
    }
}
