<?php

declare(strict_types=1);

namespace App\Repositories;

final class UserIntroViewerStateRepository
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    /**
     * @return array{last_shown_user_id: ?int, all_complete_notice_shown: bool}
     */
    public function get(int $viewerUserId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT last_shown_user_id, all_complete_notice_shown FROM user_intro_viewer_state WHERE viewer_user_id = ?',
        );
        $stmt->execute([$viewerUserId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            return ['last_shown_user_id' => null, 'all_complete_notice_shown' => false];
        }

        return [
            'last_shown_user_id' => ($row['last_shown_user_id'] ?? null) !== null
                ? (int) $row['last_shown_user_id']
                : null,
            'all_complete_notice_shown' => ((int) ($row['all_complete_notice_shown'] ?? 0)) === 1,
        ];
    }

    public function setLastShown(int $viewerUserId, int $shownUserId): void
    {
        $driver = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $this->pdo->prepare(
                'INSERT INTO user_intro_viewer_state (viewer_user_id, last_shown_user_id)
                 VALUES (?, ?)
                 ON CONFLICT(viewer_user_id) DO UPDATE SET
                    last_shown_user_id = excluded.last_shown_user_id,
                    updated_at = datetime(\'now\')',
            );
            $stmt->execute([$viewerUserId, $shownUserId]);

            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO user_intro_viewer_state (viewer_user_id, last_shown_user_id)
             VALUES (?, ?)
             ON DUPLICATE KEY UPDATE last_shown_user_id = VALUES(last_shown_user_id)',
        );
        $stmt->execute([$viewerUserId, $shownUserId]);
    }

    public function setAllCompleteNoticeShown(int $viewerUserId, bool $shown): void
    {
        $flag = $shown ? 1 : 0;
        $driver = $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $this->pdo->prepare(
                'INSERT INTO user_intro_viewer_state (viewer_user_id, all_complete_notice_shown)
                 VALUES (?, ?)
                 ON CONFLICT(viewer_user_id) DO UPDATE SET
                    all_complete_notice_shown = excluded.all_complete_notice_shown,
                    updated_at = datetime(\'now\')',
            );
            $stmt->execute([$viewerUserId, $flag]);

            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO user_intro_viewer_state (viewer_user_id, all_complete_notice_shown)
             VALUES (?, ?)
             ON DUPLICATE KEY UPDATE all_complete_notice_shown = VALUES(all_complete_notice_shown)',
        );
        $stmt->execute([$viewerUserId, $flag]);
    }
}