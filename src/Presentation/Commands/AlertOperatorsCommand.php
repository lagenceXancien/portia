<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Doctrine\ORM\EntityManagerInterface;
use Shared\Infrastructure\Email\EmailService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AdminPermission;
use User\Domain\ValueObjects\Role;
use User\Domain\ValueObjects\Status;

/**
 * Prévient les administrateurs de la plateforme d'un incident d'exploitation
 * (une sauvegarde en échec, par exemple). Le détail arrive sur l'entrée
 * standard ; OPS_ALERT_EMAIL ajoute des adresses, séparées par des virgules.
 *
 *   journalctl -u avatawork-backup -n 30 | bin/console app:ops:alert "Sauvegarde en échec"
 */
final class AlertOperatorsCommand extends Command
{
    public function __construct(private EntityManagerInterface $em, private EmailService $mail)
    {
        parent::__construct('app:ops:alert');
    }

    protected function configure(): void
    {
        $this->setDescription('Envoie une alerte d’exploitation aux administrateurs.')
            ->addArgument('subject', InputArgument::REQUIRED, 'Objet du message.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Only the active admins whose role receives the alerts (admin roles, lot 4).
        $recipients = [];
        $admins = $this->em->getRepository(UserEntity::class)
            ->findBy(['role' => Role::ADMIN, 'status' => Status::ACTIVE]);
        foreach ($admins as $admin) {
            $address = $admin->getEmail()?->value;
            if ($address !== null && $admin->canAdmin(AdminPermission::ALERTS_RECEIVE)) {
                $recipients[] = $address;
            }
        }
        foreach (explode(',', (string) env('OPS_ALERT_EMAIL', '')) as $extra) {
            if (filter_var(trim($extra), FILTER_VALIDATE_EMAIL)) {
                $recipients[] = trim($extra);
            }
        }
        $recipients = array_values(array_unique($recipients));
        if ($recipients === []) {
            $output->writeln('<error>Aucun destinataire : ni administrateur actif, ni OPS_ALERT_EMAIL.</error>');
            return Command::FAILURE;
        }

        $detail = stream_isatty(STDIN) ? '' : trim((string) stream_get_contents(STDIN));
        $host = gethostname() ?: 'serveur';
        $this->mail->sendTextOrFail(
            $recipients,
            '[' . $host . '] ' . (string) $input->getArgument('subject'),
            (string) $input->getArgument('subject') . "\n\nServeur : " . $host . "\nDate : " . gmdate('Y-m-d H:i') . " UTC\n\n" . $detail . "\n"
        );
        $output->writeln('Alerte envoyée à ' . count($recipients) . ' destinataire(s).');

        return Command::SUCCESS;
    }
}
