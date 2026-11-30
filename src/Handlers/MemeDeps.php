<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Config;
use App\Repositories\MemeRepository;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserRepository;
use App\Services\DailyMemeService;
use App\Services\MemeDaySettingsService;
use App\Services\MemeService;
use App\Telegram\InteractiveMenuService;
use App\Text\TextRepository;

final class MemeDeps
{
    public const FLOW_UPLOAD = 'meme_upload';

    public function __construct(
        public readonly Config $config,
        public readonly UserRepository $users,
        public readonly UserFlowRepository $flows,
        public readonly MemeRepository $memes,
        public readonly TextRepository $texts,
        public readonly InteractiveMenuService $interactiveMenus,
        public readonly MemeService $service,
        public readonly DailyMemeService $daily,
        public readonly MemeDaySettingsService $memeDaySettings,
    ) {
    }
}