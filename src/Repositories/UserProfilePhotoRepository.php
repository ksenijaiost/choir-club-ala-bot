<?php

declare(strict_types=1);

namespace App\Repositories;

final class UserProfilePhotoRepository
{
    public const MAX_PHOTOS = 3;

    public function __construct(private readonly \PDO $pdo)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForUser(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM user_profile_photos WHERE user_id = ? ORDER BY position ASC',
        );
        $stmt->execute([$userId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    public function countForUser(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM user_profile_photos WHERE user_id = ?');
        $stmt->execute([$userId]);

        return (int) $stmt->fetchColumn();
    }

    public function addPhoto(int $userId, string $fileId): ?int
    {
        $count = $this->countForUser($userId);
        if ($count >= self::MAX_PHOTOS) {
            return null;
        }

        $position = $count + 1;
        $stmt = $this->pdo->prepare(
            'INSERT INTO user_profile_photos (user_id, telegram_file_id, position) VALUES (?, ?, ?)',
        );
        $stmt->execute([$userId, $fileId, $position]);

        return $position;
    }

    public function deleteAllForUser(int $userId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM user_profile_photos WHERE user_id = ?');
        $stmt->execute([$userId]);
    }
}