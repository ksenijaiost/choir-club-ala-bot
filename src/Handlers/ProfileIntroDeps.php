<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Config;
use App\Repositories\JobDeliveryRepository;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserProfilePhotoRepository;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Services\IntroDayService;
use App\Services\ParticipantListService;
use App\Services\ProfileBirthdayFormatter;
use App\Services\ProfileCardService;
use App\Services\ProfileSummaryPresenter;
use App\Services\UserRolePresenter;
use App\Services\AchievementService;
use App\Services\VoicePartMultiKeyboard;
use App\Telegram\InteractiveMenuService;
use App\Text\TextRepository;

final class ProfileIntroDeps
{
    public function __construct(
        public readonly Config $config,
        public readonly UserRepository $users,
        public readonly UserFlowRepository $flows,
        public readonly UserProfilePhotoRepository $profilePhotos,
        public readonly TextRepository $texts,
        public readonly InteractiveMenuService $interactiveMenus,
        public readonly AccessControl $access,
        public readonly ProfileBirthdayFormatter $birthdays,
        public readonly ProfileCardService $cards,
        public readonly IntroDayService $introDay,
        public readonly ParticipantListService $participantLists,
        public readonly VoicePartMultiKeyboard $partPicker,
        public readonly UserRolePresenter $roles,
        public readonly ProfileSummaryPresenter $summary,
        public readonly JobDeliveryRepository $jobDeliveries,
        public readonly ?AchievementService $achievements = null,
    ) {
    }
}