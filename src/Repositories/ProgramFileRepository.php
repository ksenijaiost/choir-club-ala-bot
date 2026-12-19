<?php

declare(strict_types=1);

namespace App\Repositories;

final class ProgramFileRepository
{
    public const MAX_FILES = 10;

    public const CAPTION_MAX = 1000;

    public function __construct(
        private readonly \PDO $pdo,
        private readonly ProgramRepository $programs,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForProgram(int $programId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM program_files WHERE program_id = ? ORDER BY position ASC, id ASC'
        );
        $stmt->execute([$programId]);

        return $stmt->fetchAll() ?: [];
    }

    public function countForProgram(int $programId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM program_files WHERE program_id = ?');
        $stmt->execute([$programId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return int|false file id or false when limit reached
     */
    public function addFile(
        int $programId,
        string $mediaType,
        string $fileId,
        ?string $fileName,
        ?string $caption,
        ?int $uploadedByUserId,
    ): int|false {
        if ($this->countForProgram($programId) >= self::MAX_FILES) {
            return false;
        }

        $position = $this->countForProgram($programId);
        $stmt = $this->pdo->prepare(
            'INSERT INTO program_files (program_id, media_type, file_id, file_name, caption, position, uploaded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $programId,
            $mediaType,
            $fileId,
            $fileName,
            $caption !== null && $caption !== '' ? mb_substr($caption, 0, self::CAPTION_MAX) : null,
            $position,
            $uploadedByUserId,
        ]);

        $this->programs->markContentChanged($programId);

        return (int) $this->pdo->lastInsertId();
    }

    public function deleteFile(int $fileId, int $programId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM program_files WHERE id = ? AND program_id = ?');
        $stmt->execute([$fileId, $programId]);
        if ($stmt->rowCount() < 1) {
            return false;
        }

        $this->programs->markContentChanged($programId);
        $this->reindexPositions($programId);

        return true;
    }

    private function reindexPositions(int $programId): void
    {
        $rows = $this->listForProgram($programId);
        $position = 0;
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $stmt = $this->pdo->prepare('UPDATE program_files SET position = ? WHERE id = ?');
            $stmt->execute([$position, $id]);
            $position++;
        }
    }
}