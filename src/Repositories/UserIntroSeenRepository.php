<?php

declare(strict_types=1);

namespace App\Repositories;

final class UserIntroSeenRepository
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    public function markSeen(int $viewerUserId, int $shownUserId): void
    {
        $driver = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $this->pdo->prepare(
                'INSERT OR REPLACE INTO user_intro_seen (viewer_user_id, shown_user_id, shown_at)
                 VALUES (?, ?, datetime(\'now\'))',
            );
            $stmt->execute([$viewerUserId, $shownUserId]);

            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO user_intro_seen (viewer_user_id, shown_user_id) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE shown_at = CURRENT_TIMESTAMP',
        );
        $stmt->execute([$viewerUserId, $shownUserId]);
    }

    public function hasSeen(int $viewerUserId, int $shownUserId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM user_intro_seen WHERE viewer_user_id = ? AND shown_user_id = ? LIMIT 1',
        );
        $stmt->execute([$viewerUserId, $shownUserId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param list<int> $candidateIds
     * @return list<int>
     */
    public function filterUnseen(int $viewerUserId, array $candidateIds): array
    {
        if ($candidateIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($candidateIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT shown_user_id FROM user_intro_seen
             WHERE viewer_user_id = ? AND shown_user_id IN ({$placeholders})",
        );
        $stmt->execute([$viewerUserId, ...$candidateIds]);
        $seen = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $seen[(int) $row['shown_user_id']] = true;
        }

        $out = [];
        foreach ($candidateIds as $id) {
            if (!isset($seen[$id])) {
                $out[] = $id;
            }
        }

        return $out;
    }
}