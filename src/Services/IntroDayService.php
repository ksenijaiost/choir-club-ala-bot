<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\UserIntroSeenRepository;
use App\Repositories\UserIntroViewerStateRepository;
use App\Repositories\UserRepository;

final class IntroDayService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly UserIntroSeenRepository $seen,
        private readonly UserIntroViewerStateRepository $viewerState,
        private readonly mixed $randomInt = null,
    ) {
    }

    public function allCompleteNoticeShown(int $viewerUserId): bool
    {
        return $this->viewerState->get($viewerUserId)['all_complete_notice_shown'];
    }

    /**
     * @return array{
     *   status: 'ok'|'empty'|'no_more'|'all_complete',
     *   subject?: array<string, mixed>
     * }
     */
    public function pickNext(int $viewerUserId): array
    {
        $candidates = $this->users->listIntroCandidates($viewerUserId);
        if ($candidates === []) {
            return ['status' => 'empty'];
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $candidates);
        $unseenIds = $this->seen->filterUnseen($viewerUserId, $ids);
        $state = $this->viewerState->get($viewerUserId);

        if ($unseenIds !== [] && $state['all_complete_notice_shown']) {
            $this->viewerState->setAllCompleteNoticeShown($viewerUserId, false);
            $state['all_complete_notice_shown'] = false;
        }

        $pickId = null;

        if ($unseenIds !== []) {
            $pickId = $this->pickRandomId($unseenIds);
        } else {
            $pool = $ids;
            $last = $state['last_shown_user_id'];
            if ($last !== null) {
                if (count($pool) > 1) {
                    $pool = array_values(array_filter($pool, static fn (int $id): bool => $id !== $last));
                } elseif ((int) $pool[0] === (int) $last) {
                    return ['status' => 'no_more'];
                }
            }
            if ($pool === []) {
                return ['status' => 'no_more'];
            }
            if (!$state['all_complete_notice_shown']) {
                $this->viewerState->setAllCompleteNoticeShown($viewerUserId, true);

                return ['status' => 'all_complete'];
            }
            $pickId = $this->pickRandomId($pool);
        }

        if ($pickId === null) {
            return ['status' => 'empty'];
        }

        $subject = null;
        foreach ($candidates as $row) {
            if ((int) ($row['id'] ?? 0) === $pickId) {
                $subject = $row;
                break;
            }
        }
        if ($subject === null) {
            $subject = $this->users->findById($pickId);
        }
        if ($subject === null) {
            return ['status' => 'empty'];
        }

        $this->seen->markSeen($viewerUserId, $pickId);
        $this->viewerState->setLastShown($viewerUserId, $pickId);

        return [
            'status' => 'ok',
            'subject' => $subject,
        ];
    }

    /**
     * @param list<int> $ids
     */
    private function pickRandomId(array $ids): int
    {
        if ($ids === []) {
            throw new \InvalidArgumentException('empty ids');
        }
        if (count($ids) === 1) {
            return $ids[0];
        }

        $max = count($ids) - 1;
        $picker = $this->randomInt;
        $index = is_callable($picker) ? $picker($max) : random_int(0, $max);

        return $ids[$index];
    }
}