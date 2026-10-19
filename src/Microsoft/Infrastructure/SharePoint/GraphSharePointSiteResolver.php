<?php

declare(strict_types=1);

namespace Microsoft\Infrastructure\SharePoint;

use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphClientInterface;
use Microsoft\Application\Graph\GraphRequest;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointSiteCandidate;
use Microsoft\Application\SharePoint\SharePointSiteResolverInterface;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Domain\ValueObjects\GraphAccessMode;

final class GraphSharePointSiteResolver implements SharePointSiteResolverInterface
{
    public function __construct(private GraphClientInterface $graph, private SharePointUrlPolicy $urls)
    {
    }
    public function byUrl(GraphSecurityContext $context, string $url): SharePointSiteCandidate
    {
        $this->assertDelegated($context);
        $canonical = $this->urls->canonicalize($url);
        $host = $this->urls->hostname($canonical);
        $path = (string) parse_url($canonical, PHP_URL_PATH);
        return $this->resolve($context, '/v1.0/sites/' . rawurlencode($host) . ':' . $path . '?$select=id,webUrl');
    }
    public function byId(GraphSecurityContext $context, string $siteId): SharePointSiteCandidate
    {
        $this->assertDelegated($context);
        return $this->resolve($context, '/v1.0/sites/' . rawurlencode($siteId) . '?$select=id,webUrl');
    }
    private function resolve(GraphSecurityContext $context, string $path): SharePointSiteCandidate
    {
        $payload = $this->graph->request($context, GraphCapability::BROWSE, new GraphRequest('GET', $path))->json();
        $id = $payload['id'] ?? null;
        $webUrl = $payload['webUrl'] ?? null;
        if (!is_string($id) || $id === '' || !is_string($webUrl)) {
            throw new GraphClientException('SHAREPOINT_SITE_INVALID', 'Microsoft returned an invalid site.');
        }
        $canonical = $this->urls->canonicalize($webUrl);
        return new SharePointSiteCandidate($id, $canonical, $this->urls->hostname($canonical));
    }
    private function assertDelegated(GraphSecurityContext $context): void
    {
        if ($context->mode !== GraphAccessMode::DELEGATED) {
            throw new GraphClientException('SHAREPOINT_DELEGATED_REQUIRED', 'Interactive SharePoint access requires delegation.');
        }
    }
}
