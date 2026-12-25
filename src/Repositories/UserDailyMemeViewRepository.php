<?php

declare(strict_types=1);

namespace App\Repositories;

final class UserDailyMemeViewRepository
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    public function record(int $userId, string $viewDate): void
    {
        $driver = (string) $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $this->pdo->prepare(
                'INSERT OR IGNORE INTO user_daily_meme_views (user_id, view_date) VALUES (?, ?)',
            )->execute([$userId, $viewDate]);

            return;
        }

        $this->pdo->prepare(
            'INSERT IGNORE INTO user_daily_meme_views (user_id, view_date) VALUES (?, ?)',
        )->execute([$userId, $viewDate]);
    }

    /**
     * @return list<string>
     */
    public function listDatesForUser(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT view_date FROM user_daily_meme_views WHERE user_id = ? ORDER BY view_date ASC',
        );
        $stmt->execute([$userId]);
        $dates = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
            $dates[] = (string) $row['view_date'];
        }

        return $dates;
    }
}
