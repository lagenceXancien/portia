<?php

declare(strict_types=1);

namespace Tests\Unit\Companion;

use Companion\Infrastructure\CompanionReleases;
use Easy\Router\Dispatcher;
use Easy\Router\Mapper\AttributeMapper;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\Companion\CompanionReleaseRequestHandler;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;

/** The Portia app handed out from the private storage: the download, and the answer its updater reads. */
final class CompanionReleaseRequestHandlerTest extends TestCase
{
    private string $private;

    protected function setUp(): void
    {
        $this->private = sys_get_temp_dir() . '/companion-releases-' . bin2hex(random_bytes(6));
        mkdir($this->private . '/companion/windows', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->private . '/companion/windows/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->private . '/companion/windows');
        rmdir($this->private . '/companion');
        rmdir($this->private);
    }

    public function testTheNewestSignedInstallerIsDownloaded(): void
    {
        $this->release('0.5.0');
        $this->release('0.10.0');
        $this->release('0.9.0');

        $response = $this->download('windows');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('installer 0.10.0', (string) $response->getBody());
        $this->assertStringContainsString('attachment; filename="Portia_0.10.0_x64-setup.exe"', $response->getHeaderLine('Content-Disposition'));
        $this->assertSame('application/octet-stream', $response->getHeaderLine('Content-Type'));
    }

    public function testTheVersionAnUpdateNamesIsDownloaded(): void
    {
        $this->release('0.5.0');
        $this->release('0.5.1');

        $this->assertSame('installer 0.5.0', (string) $this->download('windows', ['version' => '0.5.0'])->getBody());
        $this->assertSame(404, $this->download('windows', ['version' => '0.4.0'])->getStatusCode());
    }

    public function testAnInstallerWithoutItsSignatureIsNotHandedOut(): void
    {
        $this->release('0.5.0');
        file_put_contents($this->private . '/companion/windows/Portia_0.6.0_x64-setup.exe', 'unsigned');
        file_put_contents($this->private . '/companion/windows/notes.txt', 'not an installer');

        $this->assertSame('installer 0.5.0', (string) $this->download('windows')->getBody());
        $this->assertNull($this->update('windows', 'x86_64', '0.5.0'));
    }

    public function testNothingToDownloadBeforeARelease(): void
    {
        $this->assertSame(404, $this->download('windows')->getStatusCode());
    }

    public function testAnOlderAppIsOfferedTheNewestVersion(): void
    {
        $this->release('0.5.0');
        $this->release('0.5.1');

        $response = $this->handle('/api/companion/updates/windows/x86_64/0.5.0', ['platform' => 'windows', 'arch' => 'x86_64', 'version' => '0.5.0']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'version' => '0.5.1',
            'url' => 'https://portia.test/api/companion/download/windows?version=0.5.1',
            'signature' => 'signature of 0.5.1',
        ], json_decode((string) $response->getBody(), true));
    }

    public function testAnUpToDateAppGetsAnEmptyAnswer(): void
    {
        $this->release('0.5.1');

        foreach (['0.5.1', '0.6.0', 'v0.5.1'] as $current) {
            $response = $this->handle('/api/companion/updates/windows/x86_64/' . $current, ['platform' => 'windows', 'arch' => 'x86_64', 'version' => $current]);
            $this->assertSame(204, $response->getStatusCode(), $current);
            $this->assertSame('', (string) $response->getBody(), $current);
        }
    }

    public function testAnotherArchitectureIsNotOfferedTheX64Installer(): void
    {
        $this->release('0.5.1');

        $this->assertNull($this->update('windows', 'aarch64', '0.5.0'));
    }

    public function testAnUnknownPlatformIsRefused(): void
    {
        $this->release('0.5.1');

        $this->assertSame(404, $this->download('macos')->getStatusCode());
        $update = $this->handle('/api/companion/updates/macos/x86_64/0.5.0', ['platform' => 'macos', 'arch' => 'x86_64', 'version' => '0.5.0']);
        $this->assertSame(404, $update->getStatusCode());
    }

    /** The addresses the app and the page really ask, through the router (live 15/12: « x86_64 » is not a slug). */
    public function testTheRouterLeadsTheAppsAddressesHere(): void
    {
        $dispatcher = new Dispatcher(new class implements ContainerInterface {
            public function get(string $id): object
            {
                return (new ReflectionClass($id))->newInstanceWithoutConstructor();
            }

            public function has(string $id): bool
            {
                return class_exists($id);
            }
        });
        $mapper = new AttributeMapper();
        $mapper->addPath(dirname(__DIR__, 3) . '/src/Presentation/RequestHandlers/Api/Companion');
        $mapper->disableCaching();
        $dispatcher->pushMapper($mapper);

        $update = $dispatcher->dispatch(new ServerRequest([], [], 'https://portia.test/api/companion/updates/windows/x86_64/0.5.0', 'GET'));
        $this->assertInstanceOf(CompanionReleaseRequestHandler::class, $update->getRequestHandler());
        $params = [];
        foreach ($update->getParams() as $param) {
            $params[$param->getKey()] = $param->getValue();
        }
        $this->assertSame(['platform' => 'windows', 'arch' => 'x86_64', 'version' => '0.5.0'], $params);

        $download = $dispatcher->dispatch(new ServerRequest([], [], 'https://portia.test/api/companion/download/windows', 'GET'));
        $this->assertInstanceOf(CompanionReleaseRequestHandler::class, $download->getRequestHandler());
    }

    private function release(string $version): void
    {
        $installer = $this->private . '/companion/windows/Portia_' . $version . '_x64-setup.exe';
        file_put_contents($installer, 'installer ' . $version);
        file_put_contents($installer . '.sig', "signature of {$version}\n");
    }

    /** @param array<string,string> $query */
    private function download(string $platform, array $query = []): ResponseInterface
    {
        return $this->handle('/api/companion/download/' . $platform, ['platform' => $platform], $query);
    }

    /** The JSON the updater would read, null for an empty answer. */
    private function update(string $platform, string $arch, string $version): ?array
    {
        $response = $this->handle("/api/companion/updates/{$platform}/{$arch}/{$version}", compact('platform', 'arch', 'version'));

        return $response->getStatusCode() === 204 ? null : json_decode((string) $response->getBody(), true);
    }

    /**
     * @param array<string,string> $attributes
     * @param array<string,string> $query
     */
    private function handle(string $path, array $attributes, array $query = []): ResponseInterface
    {
        $request = (new ServerRequest([], [], 'https://portia.test' . $path, 'GET'))->withQueryParams($query);
        foreach ($attributes as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }

        return (new CompanionReleaseRequestHandler(new CompanionReleases($this->private)))->handle($request);
    }
}
