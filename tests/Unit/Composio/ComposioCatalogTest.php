<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Composio\Application\ComposioRequestException;
use Composio\Domain\Events\ConnectionRefusedEvent;
use Composio\Infrastructure\Http\ComposioCatalog;
use Composio\Infrastructure\Http\ComposioClient;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\SimpleCache\CacheInterface;

final class ComposioCatalogTest extends TestCase
{
    public function testLaterPagesSupplyMailboxActionsAndDeduplicateOverlaps(): void
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects(self::exactly(2))->method('sendRequest')->willReturnCallback(
            static function (RequestInterface $request): Response {
                parse_str($request->getUri()->getQuery(), $query);
                self::assertSame('outlook', $query['toolkit_slug']);
                $payload = isset($query['cursor'])
                    ? ['items' => [['slug' => 'OUTLOOK_CREATE_DRAFT'], ['slug' => 'OUTLOOK_LIST_MESSAGES']], 'next_cursor' => null]
                    : ['items' => [['slug' => 'OUTLOOK_CREATE_DRAFT']], 'next_cursor' => 'next+/='];
                if (isset($query['cursor'])) {
                    self::assertSame('next+/=', $query['cursor']);
                }
                $response = new Response();
                $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));
                $response->getBody()->rewind();
                return $response;
            },
        );
        $actions = (new ComposioCatalog(new ComposioClient($transport, new RequestFactory(), new StreamFactory(), 'test')))->actions('outlook');
        self::assertSame(['OUTLOOK_CREATE_DRAFT', 'OUTLOOK_LIST_MESSAGES'], array_column($actions, 'slug'));
    }

    /** @dataProvider refusals */
    public function testARefusedAccountIsSaidAndAnyOtherFailureIsNot(int $status, string $slug, int $said): void
    {
        $response = new Response('php://memory', $status);
        $response->getBody()->write('{"error":{"message":"no","slug":"' . $slug . '"}}');
        $response->getBody()->rewind();
        $transport = $this->createMock(ClientInterface::class);
        $transport->method('sendRequest')->willReturn($response);
        $events = $this->createMock(EventDispatcherInterface::class);
        $events->expects(self::exactly($said))->method('dispatch')
            ->with(new ConnectionRefusedEvent('user', 'ca_1'))->willReturnArgument(0);

        $this->expectException(ComposioRequestException::class);
        (new ComposioCatalog(new ComposioClient($transport, new RequestFactory(), new StreamFactory(), 'test'), null, $events))
            ->execute('GMAIL_FETCH_EMAILS', 'ca_1', 'user', []);
    }

    /** @return iterable<string,array{int,string,int}> */
    public static function refusals(): iterable
    {
        yield 'removed' => [404, 'ActionExecute_ConnectedAccountNotFound', 1];
        yield 'no such action' => [404, 'Tool_ToolNotFound', 0];
        yield 'too many calls' => [429, 'RateLimited', 0];
    }

    public function testRepeatedCursorFailsWithoutCachingIncompleteCatalogue(): void
    {
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects(self::exactly(2))->method('sendRequest')->willReturnCallback(static function (): Response {
            $response = new Response();
            $response->getBody()->write('{"items":[],"next_cursor":"repeated"}');
            $response->getBody()->rewind();
            return $response;
        });
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::never())->method('set');
        $this->expectException(ComposioRequestException::class);
        (new ComposioCatalog(new ComposioClient($transport, new RequestFactory(), new StreamFactory(), 'test'), $cache))->actions('outlook');
    }

    /** 14/11: what Composio writes for its screens leaves; schema keywords go, a parameter named « title » stays. */
    public function testTheModelReadsTheSchemaWithoutItsScreenFields(): void
    {
        $schema = ['type' => 'object', 'title' => 'Request', 'properties' => [
            'title' => ['type' => 'string', 'title' => 'Title', 'description' => 'The page title.', 'human_parameter_name' => 'Title', 'human_parameter_description' => 'Name it.'],
            'to' => ['type' => 'array', 'items' => ['type' => 'object', 'title' => 'Recipient', 'properties' => ['email' => ['type' => 'string', 'title' => 'Email']]]],
            'when' => ['anyOf' => [['type' => 'string', 'title' => 'Date'], ['type' => 'null']], 'examples' => ['2026-11-14']],
        ], 'required' => ['title']];

        self::assertSame(['type' => 'object', 'properties' => [
            'title' => ['type' => 'string', 'description' => 'The page title.'],
            'to' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['email' => ['type' => 'string']]]],
            'when' => ['anyOf' => [['type' => 'string'], ['type' => 'null']], 'examples' => ['2026-11-14']],
        ], 'required' => ['title']], ComposioCatalog::forModel($schema));
    }
    /** Verrou 7 (08/12): a file field also takes the id of a document of Portia. */
    public function testAFileFieldTakesAPortiaDocument(): void
    {
        $field = ['type' => 'object', 'file_uploadable' => true, 'properties' => ['s3key' => ['type' => 'string']]];
        $model = ComposioCatalog::forModel(['type' => 'object', 'properties' => ['attachment' => $field]]);

        self::assertSame([ComposioCatalog::PORTIA_FILE], $model['properties']['attachment']['anyOf'][0]['required']);
        self::assertSame($field, $model['properties']['attachment']['anyOf'][1]);
    }

    /** Verrou 7 (08/12): the file is asked an address, sent there, and named by the key Composio gave. */
    public function testUploadSendsTheBytesWhereComposioSays(): void
    {
        $seen = [];
        $transport = $this->createMock(ClientInterface::class);
        $transport->expects(self::exactly(2))->method('sendRequest')->willReturnCallback(
            static function (RequestInterface $request) use (&$seen): Response {
                $seen[] = [$request->getMethod(), (string) $request->getUri(), $request->getHeaderLine('Content-Type'), (string) $request->getBody()];
                $response = new Response();
                if ($request->getMethod() === 'POST') {
                    $response->getBody()->write('{"key":"k/1.pdf","new_presigned_url":"https://bucket.test/put","metadata":{"storage_backend":"s3"}}');
                    $response->getBody()->rewind();
                }
                return $response;
            },
        );
        $file = (new ComposioCatalog(new ComposioClient($transport, new RequestFactory(), new StreamFactory(), 'test')))
            ->upload('outlook', 'OUTLOOK_CREATE_DRAFT', 'devis.pdf', 'application/pdf', '%PDF-1');

        self::assertSame(['name' => 'devis.pdf', 'mimetype' => 'application/pdf', 's3key' => 'k/1.pdf'], $file);
        self::assertStringContainsString('/files/upload/request', $seen[0][1]);
        self::assertSame(md5('%PDF-1'), json_decode($seen[0][3], true)['md5']);
        self::assertSame(['PUT', 'https://bucket.test/put', 'application/pdf', '%PDF-1'], $seen[1]);
    }
}
