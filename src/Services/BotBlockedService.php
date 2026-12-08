<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\UserRepository;

final class BotBlockedService
{
    public function __construct(private readonly UserRepository $users)
    {
    }

    public function markByTelegramId(int $telegramId): void
    {
        if ($telegramId <= 0) {
            return;
        }

        $user = $this->users->findByTelegramId($telegramId);
        if ($user === null) {
            return;
        }

        $this->users->setBotBlockedAt((int) $user['id']);
    }

    public function clearByTelegramId(int $telegramId): void
    {
        if ($telegramId <= 0) {
            return;
        }

        $user = $this->users->findByTelegramId($telegramId);
        if ($user === null || ($user['bot_blocked_at'] ?? null) === null) {
            return;
        }

        $this->users->clearBotBlockedAt((int) $user['id']);
    }

    public function recordDeliveryFailure(int $telegramId, \Throwable $e): void
    {
        if ($telegramId <= 0) {
            return;
        }

        if (TelegramDeliveryReason::codeFromThrowable($e) !== TelegramDeliveryReason::BLOCKED) {
            return;
        }

        $this->markByTelegramId($telegramId);
    }
}