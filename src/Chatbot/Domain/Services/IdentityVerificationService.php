<?php

declare(strict_types=1);

namespace Chatbot\Domain\Services;

use Chatbot\Domain\Entities\ChatbotEntity;

class IdentityVerificationService
{
    public function verify(ChatbotEntity $bot, string $userId, string $userHash): bool
    {
        $config = $bot->getConfig()->data;

        if (empty($config['identity_verification'])) {
            return true;
        }

        if ($userId === '' || $userHash === '') {
            return false;
        }

        $secretKey = $bot->getSecretKey()->value;
        $expectedHash = hash_hmac('sha256', $userId, $secretKey);

        return hash_equals($expectedHash, $userHash);
    }
}
