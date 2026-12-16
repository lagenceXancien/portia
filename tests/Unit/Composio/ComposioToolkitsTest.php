<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Composio\Application\ComposioToolkits;
use Option\Application\OptionSecretPolicy;
use PHPUnit\Framework\TestCase;

final class ComposioToolkitsTest extends TestCase
{
    public function testNothingIsOpenUntilAnAdministratorOpensIt(): void
    {
        $this->assertSame([], (new ComposioToolkits())->available());
        $this->assertSame([], (new ComposioToolkits([]))->available());
        $this->assertFalse((new ComposioToolkits())->isAvailable('gmail'));
    }

    /** A toolkit listed without a mode is not implicitly open. */
    public function testAToolkitWithoutAModeStaysClosed(): void
    {
        $toolkits = new ComposioToolkits(['gmail' => [], 'github' => ['mode' => 'read']]);

        $this->assertSame(['github'], $toolkits->available());
        $this->assertFalse($toolkits->isAvailable('gmail'));
    }

    public function testAnExplicitlyDisabledToolkitIsExcluded(): void
    {
        $toolkits = new ComposioToolkits([
            'gmail' => ['mode' => 'off'],
            'slack' => ['mode' => 'write'],
        ]);

        $this->assertSame(['slack'], $toolkits->available());
    }

    public function testSlugsAreNormalizedAndRubbishIsDropped(): void
    {
        $toolkits = new ComposioToolkits([
            ' GMail ' => ['mode' => 'read'],
            'drop table' => ['mode' => 'read'],
        ]);

        $this->assertSame(['gmail'], $toolkits->available());
        $this->assertTrue($toolkits->isAvailable('GMAIL'));
    }

    public function testLabelsAreDerivedRatherThanMaintained(): void
    {
        $toolkits = new ComposioToolkits(['google_drive' => ['mode' => 'read']]);

        $this->assertSame('Google Drive', $toolkits->label('google_drive'));
    }

    public function testConfiguringAnApiKeyOpensAllToolkitsByDefault(): void
    {
        $toolkits = new ComposioToolkits(null, 'ak_live');

        $this->assertTrue($toolkits->isOpenAll());
        $this->assertTrue($toolkits->isOpenAllEnabled());
        $this->assertSame('write', $toolkits->defaultMode());
        $this->assertTrue($toolkits->isAvailable('notion'));
        $this->assertTrue($toolkits->isAvailable('HUBSPOT'));
        $this->assertTrue($toolkits->allowsWriting('notion'));
        $this->assertFalse($toolkits->isAvailable('drop table'));
    }

    public function testSentinelOrBlankApiKeyDoesNotEnableOpenAll(): void
    {
        $this->assertFalse((new ComposioToolkits(null, ''))->isOpenAll());
        $this->assertFalse((new ComposioToolkits(null, '   '))->isOpenAll());
        $this->assertFalse((new ComposioToolkits(null, OptionSecretPolicy::SENTINEL))->isOpenAll());
        $this->assertFalse((new ComposioToolkits(null, 'COMPOSIO_API_KEY='))->isOpenAll());
        $this->assertTrue((new ComposioToolkits(null, 'COMPOSIO_API_KEY=ak_live'))->isOpenAll());
        $this->assertFalse((new ComposioToolkits(null, null, true))->isOpenAll());
    }

    public function testExplicitOpenAllFalseRestoresManualAllowlist(): void
    {
        $toolkits = new ComposioToolkits(
            ['gmail' => ['mode' => 'read']],
            'ak_live',
            false,
        );

        $this->assertFalse($toolkits->isOpenAll());
        $this->assertFalse($toolkits->isOpenAllEnabled());
        $this->assertTrue($toolkits->isAvailable('gmail'));
        $this->assertFalse($toolkits->isAvailable('notion'));
    }

    public function testPerToolkitOverridesAndDefaultModeWinInOpenAllMode(): void
    {
        $toolkits = new ComposioToolkits(
            [
                'blocked' => ['mode' => 'off'],
                'gmail' => ['mode' => 'write', 'auth_config_id' => 'ac_custom'],
            ],
            'ak_live',
            null,
            'read',
        );

        $this->assertTrue($toolkits->isOpenAll());
        $this->assertSame('read', $toolkits->defaultMode());
        $this->assertFalse($toolkits->isAvailable('blocked'));
        $this->assertFalse($toolkits->allowsWriting('blocked'));
        $this->assertTrue($toolkits->isAvailable('slack'));
        $this->assertFalse($toolkits->allowsWriting('slack'));
        $this->assertTrue($toolkits->isAvailable('gmail'));
        $this->assertTrue($toolkits->allowsWriting('gmail'));
        $this->assertSame('ac_custom', $toolkits->authConfig('gmail'));
    }
}
