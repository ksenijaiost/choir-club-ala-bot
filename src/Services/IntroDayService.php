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

    /**
     * @return array{
     *   status: 'ok'|'empty',
     *   subject?: array<string, mixed>,
     *   show_all_complete_banner?: bool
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
        $showBanner = false;

        if ($unseenIds !== []) {
            $pickId = $this->pickRandomId($unseenIds);
        } else {
            $pool = $ids;
            $last = $state['last_shown_user_id'];
            if ($last !== null && count($pool) > 1) {
                $pool = array_values(array_filter($pool, static fn (int $id): bool => $id !== $last));
            }
            if ($pool === []) {
                $pool = $ids;
            }
            $pickId = $this->pickRandomId($pool);
            if (!$state['all_complete_notice_shown']) {
                $showBanner = true;
                $this->viewerState->setAllCompleteNoticeShown($viewerUserId, true);
            }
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
            'show_all_complete_banner' => $showBanner,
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