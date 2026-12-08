<?php

declare(strict_types=1);

namespace App\Repositories;

final class ChoirFactSeenRepository
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    public function markSeen(int $viewerUserId, int $factId): void
    {
        $driver = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $this->pdo->prepare(
                'INSERT OR REPLACE INTO choir_fact_seen (viewer_user_id, fact_id, shown_at)
                 VALUES (?, ?, datetime(\'now\'))',
            );
            $stmt->execute([$viewerUserId, $factId]);

            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO choir_fact_seen (viewer_user_id, fact_id) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE shown_at = CURRENT_TIMESTAMP',
        );
        $stmt->execute([$viewerUserId, $factId]);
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
            "SELECT fact_id FROM choir_fact_seen
             WHERE viewer_user_id = ? AND fact_id IN ({$placeholders})",
        );
        $stmt->execute([$viewerUserId, ...$candidateIds]);
        $seen = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $seen[(int) $row['fact_id']] = true;
        }

        $out = [];
        foreach ($candidateIds as $id) {
            if (!isset($seen[$id])) {
                $out[] = $id;
            }
        }

        return $out;
    }

    public function clearViewer(int $viewerUserId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM choir_fact_seen WHERE viewer_user_id = ?');
        $stmt->execute([$viewerUserId]);
    }
}