<?php

declare(strict_types=1);

namespace Rag\Infrastructure\Pinecone;

use JsonException;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class SymfonyPineconeTransport implements PineconeTransportInterface
{
    public function __construct(private HttpClientInterface $client)
    {
    }

    public function send(PineconeTransportRequest $request): PineconeTransportResponse
    {
        try {
            $headers = $request->headers;
            $body = $request->jsonBody ?? '';
            if ($request->multipartFile !== null) {
                $form = $this->multipart($request->multipartFile);
                $headers = array_merge($headers, $form->getPreparedHeaders()->toArray());
                $body = $form->bodyToIterable();
            }
            $response = $this->client->request($request->method, $request->url, [
                'headers' => $headers,
                'body' => $body,
                'timeout' => $request->connectTimeoutSeconds,
                'max_duration' => $request->responseTimeoutSeconds,
                'max_redirects' => 0,
            ]);
            $responseHeaders = [];
            foreach ($response->getHeaders(false) as $name => $values) {
                $responseHeaders[strtolower($name)] = implode(', ', $values);
            }

            return new PineconeTransportResponse(
                $response->getStatusCode(),
                $responseHeaders,
                $response->getContent(false),
            );
        } catch (TransportExceptionInterface | JsonException $error) {
            throw new PineconeTransportException(!in_array($request->method, ['GET', 'HEAD'], true));
        }
    }

    /** @throws JsonException */
    private function multipart(PineconeMultipartFile $file): FormDataPart
    {
        if (!is_file($file->privatePath) || !is_readable($file->privatePath)) {
            throw new PineconeClientException('PINECONE_FILE_UNAVAILABLE');
        }

        return new FormDataPart([
            'file' => DataPart::fromPath($file->privatePath, $file->safeFilename),
            'metadata' => json_encode($file->metadata, JSON_THROW_ON_ERROR),
        ]);
    }
}
