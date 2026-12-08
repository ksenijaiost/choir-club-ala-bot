<?php

declare(strict_types=1);

namespace App\Repositories;

final class ChoirInfoRepository
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function get(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM choir_info WHERE id = 1 LIMIT 1');
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? ['id' => 1] : $row;
    }

    public function updateHistoryText(string $html, ?int $updatedByUserId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE choir_info SET history_text = ?, updated_by_user_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = 1'
        );
        $stmt->execute([$html, $updatedByUserId]);
    }

    public function updateHistoryPhoto(?string $fileId, ?int $updatedByUserId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE choir_info SET history_photo_file_id = ?, updated_by_user_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = 1'
        );
        $stmt->execute([$fileId, $updatedByUserId]);
    }
}