<?php

declare(strict_types=1);

namespace AgentWork\Infrastructure\Commands;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Ce qu'une journée a facturé chez nous, à côté de ce qu'elle a coûté chez le
 * fournisseur.
 *
 * OpenAI ne donne aucun coût par demande — seulement un total par jour et par
 * projet — donc ce rapprochement est une alerte d'exploitation, jamais une
 * facture pour quelqu'un et jamais une attente imposée à un utilisateur.
 *
 * Les deux colonnes ne sont pas dans la même unité : des crédits d'un côté, la
 * devise du fournisseur de l'autre. Le rapport donne le rapport entre les deux,
 * que l'exploitant compare au tarif qu'il a publié. Aucune conversion n'est
 * inventée ici.
 */
final class MissionCostsCommand extends Command
{
    private const COSTS_URL = 'https://api.openai.com/v1/organization/costs';

    public function __construct(private MissionStore $store, private RuntimeProfile $profile, private ?HttpClientInterface $http = null)
    {
        parent::__construct('app:missions:costs');
    }

    protected function configure(): void
    {
        $this->setDescription('Compare one day of billed credits with the provider invoice for the same day.');
        $this->addOption('day', null, InputOption::VALUE_REQUIRED, 'Jour à rapprocher, au format YYYY-MM-DD (UTC).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $day = (string) ($input->getOption('day') ?? gmdate('Y-m-d', time() - 86400));
        $start = strtotime($day . ' 00:00:00 UTC');
        if ($start === false || gmdate('Y-m-d', $start) !== $day) { throw new MissionException('invalid_day'); }
        $end = $start + 86400;

        $charged = 0.0;
        $missions = 0;
        $unsettled = 0;
        foreach ($this->store->finishedBetween($start, $end) as $mission) {
            $credits = $mission['payload']['charged_credits'] ?? null;
            ++$missions;
            if ($credits === null) { ++$unsettled; continue; }
            $charged += (float) $credits;
        }

        $report = ['day' => $day, 'missions' => $missions, 'charged_credits' => round($charged, 6), 'unsettled' => $unsettled];

        // Une tranche d'un jour, une clé Admin : c'est tout ce que l'endpoint
        // accepte. Sans elle, le rapport local se lit quand même.
        $key = (string) env('AGENT_WORK_OPENAI_ADMIN_KEY', '');
        if ($key === '' || !$this->http) {
            $report['provider'] = 'admin_key_not_configured';
        } else {
            $response = $this->http->request('GET', self::COSTS_URL, [
                'headers' => ['Authorization' => 'Bearer ' . $key],
                'query' => ['start_time' => $start, 'end_time' => $end, 'bucket_width' => '1d', 'limit' => 180,
                    'group_by' => ['project_id', 'line_item']],
            ]);
            $lines = [];
            $invoiced = 0.0;
            $currency = null;
            foreach ($response->toArray()['data'] ?? [] as $bucket) {
                foreach ($bucket['results'] ?? [] as $result) {
                    $amount = (float) ($result['amount']['value'] ?? 0);
                    $invoiced += $amount;
                    $currency ??= $result['amount']['currency'] ?? null;
                    $label = ($result['project_id'] ?? 'all') . ' · ' . ($result['line_item'] ?? 'all');
                    $lines[$label] = round(($lines[$label] ?? 0) + $amount, 6);
                }
            }
            $report['provider'] = ['invoiced' => round($invoiced, 6), 'currency' => $currency, 'line_items' => $lines];
            // Le rapport entre les deux colonnes, à comparer au tarif publié.
            $report['currency_per_credit'] = $charged > 0 ? round($invoiced / $charged, 8) : null;
        }

        $output->writeln(MissionStore::json($report));

        return Command::SUCCESS;
    }
}
