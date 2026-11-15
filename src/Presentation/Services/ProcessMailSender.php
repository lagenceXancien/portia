<?php

declare(strict_types=1);

namespace Presentation\Services;

use Composio\Application\ComposioConnectionService;
use Composio\Application\ComposioRequestException;
use Composio\Domain\Entities\ComposioConnectionEntity;
use Composio\Domain\Repositories\ComposioConnectionRepositoryInterface;
use Composio\Infrastructure\Http\ComposioCatalog;
use Presentation\Validation\ValidationException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Sends the mail a process approval showed (lot 2, 15/11), as the person who approves it, from their own Outlook.
 * Portia sends exactly the text they read and corrected; the Agent that prepared it never sends anything.
 */
final class ProcessMailSender
{
    private const ACTION = 'OUTLOOK_SEND_EMAIL';

    public function __construct(
        private ComposioConnectionRepositoryInterface $connections,
        private ComposioConnectionService $composio,
        private ComposioCatalog $catalog,
    ) {
    }

    /**
     * The mail as sent: what the person wrote, checked; the one the Agent prepared where they left a field empty.
     *
     * @param array{to:string,subject:string,body:string} $prepared
     * @return array{to:string,subject:string,body:string}
     */
    public static function edited(mixed $input, array $prepared): array
    {
        $input = is_array($input) ? $input : [];
        $mail = [];
        foreach (['to' => 254, 'subject' => 200, 'body' => 20000] as $field => $length) {
            $value = trim(is_string($input[$field] ?? null) ? $input[$field] : $prepared[$field]);
            $mail[$field] = mb_substr($value, 0, $length);
        }
        if (filter_var($mail['to'], FILTER_VALIDATE_EMAIL) === false) {
            throw new ValidationException(__('Write a valid e-mail address for the recipient.'), 'to');
        }
        if ($mail['subject'] === '' || $mail['body'] === '') {
            throw new ValidationException(__('The mail needs a subject and a text.'), 'body');
        }

        return $mail;
    }

    /** @param array{to:string,subject:string,body:string} $mail */
    public function send(UserEntity $user, WorkspaceEntity $workspace, array $mail): void
    {
        if (!$this->composio->isGrantedFor($workspace) || !$this->composio->allowsWritingFor($workspace)) {
            throw new ValidationException(__('This workspace’s plan doesn’t let Portia send mail. Nothing was approved.'), 'mail');
        }
        $outlook = null;
        foreach ($this->connections->listForUser($workspace->getId(), $user->getId()) as $connection) {
            if (strtolower($connection->getToolkit()) === 'outlook' && $connection->isUsable()) {
                $outlook = $connection;
                break;
            }
        }
        if ($outlook === null) {
            throw new ValidationException(__('Connect your Outlook in Settings › Connectors to send this mail. Nothing was approved.'), 'mail');
        }
        if ($outlook->permission(self::ACTION, false) === ComposioConnectionEntity::NEVER) {
            throw new ValidationException(__('Your Outlook settings forbid sending mail from Portia. Nothing was approved.'), 'mail');
        }
        try {
            $result = $this->catalog->execute(self::ACTION, (string) $outlook->getConnectedAccountId(), (string) $user->getId(),
                ['to' => $mail['to'], 'subject' => $mail['subject'], 'body' => $mail['body'], 'is_html' => false]);
        } catch (ComposioRequestException $error) {
            error_log('process mail: ' . $error->getMessage());
            $result = ['successful' => false];
        }
        if (($result['successful'] ?? $result['success'] ?? null) === false) {
            throw new ValidationException(__('Outlook did not send the mail. Nothing was approved: try again.'), 'mail');
        }
    }
}
