<?php

declare(strict_types=1);

namespace App\Repositories;

final class UserDailyMemeRepository
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $userId, string $dateIso): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM user_daily_meme WHERE user_id = ? AND meme_date = ?',
        );
        $stmt->execute([$userId, $dateIso]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function upsert(int $userId, string $dateIso, int $memeId): void
    {
        $driver = (string) $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $this->pdo->prepare(
                'INSERT OR REPLACE INTO user_daily_meme (user_id, meme_date, meme_id) VALUES (?, ?, ?)',
            )->execute([$userId, $dateIso, $memeId]);

            return;
        }

        $this->pdo->prepare(
            'INSERT INTO user_daily_meme (user_id, meme_date, meme_id) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE meme_id = VALUES(meme_id)',
        )->execute([$userId, $dateIso, $memeId]);
    }
}