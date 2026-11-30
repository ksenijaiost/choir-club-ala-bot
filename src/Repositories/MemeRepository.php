<?php

declare(strict_types=1);

namespace App\Repositories;

final class MemeRepository
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    public function create(
        string $situation,
        string $fileId,
        string $fileUniqueId,
        string $mediaType,
        ?int $createdByUserId,
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO memes (situation, file_id, file_unique_id, media_type, created_by_user_id)
             VALUES (?, ?, ?, ?, ?)',
        );
        $stmt->execute([$situation, $fileId, $fileUniqueId, $mediaType, $createdByUserId]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByFileUniqueId(string $fileUniqueId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM memes WHERE file_unique_id = ? LIMIT 1');
        $stmt->execute([$fileUniqueId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * @return int|null id of existing or newly created row
     */
    public function createDailyIfNew(
        string $fileId,
        string $fileUniqueId,
        string $mediaType,
        ?int $createdByUserId,
    ): ?int {
        $existing = $this->findByFileUniqueId($fileUniqueId);
        if ($existing !== null) {
            return null;
        }

        return $this->create(
            \App\Domain\MemeSituation::DAILY,
            $fileId,
            $fileUniqueId,
            $mediaType,
            $createdByUserId,
        );
    }

    public function deleteByFileUniqueId(string $fileUniqueId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM memes WHERE file_unique_id = ?');
        $stmt->execute([$fileUniqueId]);

        return $stmt->rowCount() > 0;
    }

    public function deleteById(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM memes WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM memes WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listBySituation(string $situation): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM memes WHERE situation = ? ORDER BY id ASC',
        );
        $stmt->execute([$situation]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string, int>
     */
    public function countBySituation(): array
    {
        $rows = $this->pdo->query(
            'SELECT situation, COUNT(*) AS cnt FROM memes GROUP BY situation',
        )->fetchAll(\PDO::FETCH_ASSOC);

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['situation']] = (int) $row['cnt'];
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function pickRandom(string $situation): ?array
    {
        $driver = (string) $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $order = $driver === 'sqlite' ? 'RANDOM()' : 'RAND()';
        $stmt = $this->pdo->prepare(
            "SELECT * FROM memes WHERE situation = ? ORDER BY {$order} LIMIT 1",
        );
        $stmt->execute([$situation]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }
}