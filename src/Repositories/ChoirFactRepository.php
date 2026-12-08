<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Support\SqlPagination;

final class ChoirFactRepository
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    public function create(string $factText, ?int $createdByUserId): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO choir_facts (fact_text, created_by_user_id) VALUES (?, ?)'
        );
        $stmt->execute([$factText, $createdByUserId]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM choir_facts WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    public function updateText(int $id, string $factText): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE choir_facts SET fact_text = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
        );
        $stmt->execute([$factText, $id]);
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM choir_facts WHERE id = ?');
        $stmt->execute([$id]);
    }

    public function countAll(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM choir_facts')->fetchColumn();
    }

    /**
     * @return list<int>
     */
    public function listAllIds(): array
    {
        $stmt = $this->pdo->query('SELECT id FROM choir_facts ORDER BY id ASC');
        $ids = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
            $ids[] = (int) $row['id'];
        }

        return $ids;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listPage(int $page, int $perPage = 8): array
    {
        $perPage = SqlPagination::clampLimit($perPage);
        $offset = max(0, $page) * $perPage;
        $stmt = $this->pdo->prepare(
            'SELECT * FROM choir_facts ORDER BY id DESC LIMIT ? OFFSET ?'
        );
        $stmt->bindValue(1, $perPage, \PDO::PARAM_INT);
        $stmt->bindValue(2, $offset, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }
}