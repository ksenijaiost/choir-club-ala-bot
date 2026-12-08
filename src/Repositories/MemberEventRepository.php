<?php

declare(strict_types=1);

namespace App\Repositories;

final class MemberEventRepository
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    public function record(
        ?int $targetUserId,
        ?int $actorUserId,
        string $action,
        ?int $targetTelegramId,
        string $targetDisplayName,
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO member_events (
                target_user_id, actor_user_id, action, target_telegram_id, target_display_name
             ) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $targetUserId,
            $actorUserId,
            $action,
            $targetTelegramId,
            $targetDisplayName,
        ]);
    }
}