<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Repositories\ChoirFactRepository;
use App\Repositories\ChoirFactSeenRepository;
use App\Repositories\ChoirInfoRepository;
use App\Repositories\UserActionRepository;
use App\Services\ChoirFactPickerService;
use App\Services\ChoirMemberSearchService;

final class ChoirSectionDeps
{
    public function __construct(
        public readonly ProfileIntroDeps $profile,
        public readonly ChoirInfoRepository $choirInfo,
        public readonly ChoirFactRepository $choirFacts,
        public readonly ChoirFactSeenRepository $choirFactSeen,
        public readonly ChoirMemberSearchService $memberSearch,
        public readonly ChoirFactPickerService $factPicker,
        public readonly UserActionRepository $userActions,
    ) {
    }
}