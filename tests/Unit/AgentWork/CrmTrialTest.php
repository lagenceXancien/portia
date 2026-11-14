<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\CrmTrial;
use AgentWork\Infrastructure\Http\CrmTrialMcpRequestHandler;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use InvalidArgumentException;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;

/** The trial CRM of the pilot « Nouveau prospect » (14/11): no duplicate, the agency's contact rule, a lost deal says why. */
final class CrmTrialTest extends TestCase
{
    private CrmTrial $crm;
    private string $workspace = '01a1d99c-0000-7000-8000-00000000c0de';

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->crm = new CrmTrial(new MissionStore($db));
    }

    public function testTheSameCompanyWrittenOtherwiseIsFoundAndNeverDuplicated(): void
    {
        self::assertSame(CrmTrial::normalized('Sotra'), CrmTrial::normalized('SOTRA S.A.'));
        self::assertSame(CrmTrial::normalized('Société Générale'), CrmTrial::normalized('societe  generale CI'));

        $sotra = $this->crm->call($this->workspace, 'create_company', ['name' => 'SOTRA S.A.', 'sector' => 'Transport', 'sale_type' => 'paid_reco', 'contacted_at' => '2026-11-14']);
        self::assertSame('SOTRA S.A.', $sotra['name']);
        self::assertSame($sotra['id'], $this->crm->call($this->workspace, 'search_companies', ['query' => 'sotra'])['matches'][0]['id']);

        $this->refused(fn () => $this->crm->call($this->workspace, 'create_company', ['name' => 'Sotra']), 'already exists');
        $this->refused(fn () => $this->crm->call($this->workspace, 'create_company', ['name' => 'Sotraco']), 'Ask the person');
        // The person said it is another company.
        self::assertSame('Sotraco', $this->crm->call($this->workspace, 'create_company', ['name' => 'Sotraco', 'confirmed_different' => true])['name']);
        self::assertSame([], $this->crm->call($this->workspace, 'search_companies', ['query' => 'Orange'])['matches']);
    }

    public function testAContactNeedsANameAndAMailOrAPhoneAndALostDealItsReason(): void
    {
        $id = $this->crm->call($this->workspace, 'create_company', ['name' => 'Prosuma'])['id'];
        $this->refused(fn () => $this->crm->call($this->workspace, 'upsert_contact', ['company_id' => $id, 'first_name' => 'Awa', 'last_name' => 'Diop']), 'email or phone');
        $this->crm->call($this->workspace, 'upsert_contact', ['company_id' => $id, 'first_name' => 'Awa', 'last_name' => 'Diop', 'phone' => '+225 07 00 00 00']);
        $company = $this->crm->call($this->workspace, 'upsert_contact', ['company_id' => $id, 'first_name' => 'awa', 'last_name' => 'diop', 'email' => 'Awa@Prosuma.ci']);
        self::assertCount(1, $company['contacts'], 'the same person, completed');
        self::assertSame('awa@prosuma.ci', $company['contacts'][0]['email']);

        $this->refused(fn () => $this->crm->call($this->workspace, 'update_deal', ['company_id' => $id, 'status' => 'lost']), 'lost_reason');
        // The reason comes from the agency's list; « Autre » needs a word on what happened.
        $this->refused(fn () => $this->crm->call($this->workspace, 'update_deal', ['company_id' => $id, 'status' => 'lost', 'lost_reason' => 'Trop cher', 'lost_stage' => 'Devis']), 'agency');
        $this->refused(fn () => $this->crm->call($this->workspace, 'update_deal', ['company_id' => $id, 'status' => 'lost', 'lost_reason' => 'Autre', 'lost_stage' => 'Devis']), 'lost_note');
        $lost = $this->crm->call($this->workspace, 'update_deal', ['company_id' => $id, 'status' => 'lost', 'lost_reason' => 'Pas de brief reçu', 'lost_note' => 'Relancé deux fois', 'lost_stage' => 'Brief']);
        self::assertSame(['stage' => '', 'status' => 'lost', 'lost_reason' => 'Pas de brief reçu', 'lost_note' => 'Relancé deux fois', 'lost_stage' => 'Brief'], $lost['deal']);

        $this->refused(fn () => $this->crm->call($this->workspace, 'log_milestone', ['company_id' => $id, 'milestone' => 'quote_sent', 'date' => '14/11/2026']), 'YYYY-MM-DD');
        $dated = $this->crm->call($this->workspace, 'log_milestone', ['company_id' => $id, 'milestone' => 'quote_sent', 'date' => '2026-11-14']);
        self::assertSame([['milestone' => 'quote_sent', 'date' => '2026-11-14', 'note' => '']], $dated['milestones']);
        // Noted again the same day: one line. The first contact is the company's date, not a second line.
        $again = $this->crm->call($this->workspace, 'log_milestone', ['company_id' => $id, 'milestone' => 'quote_sent', 'date' => '2026-11-14', 'note' => 'Avec le devis']);
        self::assertSame([['milestone' => 'quote_sent', 'date' => '2026-11-14', 'note' => 'Avec le devis']], $again['milestones']);
        $contact = $this->crm->call($this->workspace, 'log_milestone', ['company_id' => $id, 'milestone' => 'contact', 'date' => '2026-11-03']);
        self::assertSame('2026-11-03', $contact['contacted_at']);
        self::assertCount(1, $contact['milestones']);
        $this->refused(fn () => $this->crm->call($this->workspace, 'get_company', ['company_id' => 'nope']), 'search_companies');
    }

    public function testTheMcpServerAnswersOnlyWithTheWorkspaceKey(): void
    {
        putenv('AGENT_WORK_MCP_SECRET=' . str_repeat('s', 40));
        $_ENV['AGENT_WORK_MCP_SECRET'] = str_repeat('s', 40);
        $handler = new CrmTrialMcpRequestHandler($this->crm);
        $request = fn (string $key, array $rpc) => (new ServerRequest(method: 'POST'))
            ->withAttribute('workspaceId', $this->workspace)
            ->withHeader('Authorization', 'Bearer ' . $key)
            ->withBody((new StreamFactory())->createStream(json_encode($rpc)));

        self::assertSame(401, $handler->handle($request('wrong', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']))->getStatusCode());
        $list = json_decode((string) $handler->handle($request(CrmTrial::token($this->workspace), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']))->getBody(), true);
        self::assertSame(['search_companies', 'get_company', 'create_company', 'upsert_contact', 'update_deal', 'log_milestone'], array_column($list['result']['tools'], 'name'));
        $refused = json_decode((string) $handler->handle($request(CrmTrial::token($this->workspace), [
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'get_company', 'arguments' => ['company_id' => 'nope']],
        ]))->getBody(), true);
        self::assertTrue($refused['result']['isError'], 'a refusal is the tool’s answer, for the Agent to correct itself');
        self::assertNotSame(CrmTrial::token($this->workspace), CrmTrial::token('01a1d99c-0000-7000-8000-000000000001'));
    }

    private function refused(callable $call, string $words): void
    {
        try {
            $call();
            self::fail('Expected a refusal: ' . $words);
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString($words, $error->getMessage());
        }
    }
}
