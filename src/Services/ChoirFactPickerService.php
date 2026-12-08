<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\ChoirFactRepository;
use App\Repositories\ChoirFactSeenRepository;

final class ChoirFactPickerService
{
    public function __construct(
        private readonly ChoirFactRepository $facts,
        private readonly ChoirFactSeenRepository $seen,
        private readonly mixed $randomInt = null,
    ) {
    }

    /**
     * @return array{status: 'ok'|'empty', fact?: array<string, mixed>, allow_more: bool}
     */
    public function pickNext(int $viewerUserId): array
    {
        $ids = $this->facts->listAllIds();
        if ($ids === []) {
            return ['status' => 'empty', 'allow_more' => false];
        }

        $unseen = $this->seen->filterUnseen($viewerUserId, $ids);
        $pickPool = $unseen !== [] ? $unseen : $ids;

        $pickId = $this->pickRandomId($pickPool);
        $fact = $this->facts->find($pickId);
        if ($fact === null) {
            return ['status' => 'empty', 'allow_more' => false];
        }

        $this->seen->markSeen($viewerUserId, $pickId);
        $allowMore = count($ids) > 1;

        return [
            'status' => 'ok',
            'fact' => $fact,
            'allow_more' => $allowMore,
        ];
    }

    /**
     * @param list<int> $ids
     */
    private function pickRandomId(array $ids): int
    {
        if (count($ids) === 1) {
            return $ids[0];
        }

        $max = count($ids) - 1;
        $picker = $this->randomInt;
        $index = is_callable($picker) ? $picker($max) : random_int(0, $max);

        return $ids[$index];
    }
}