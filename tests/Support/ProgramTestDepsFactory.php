<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Config;
use App\Handlers\ProgramDeps;
use App\Repositories\ProgramFileRepository;
use App\Repositories\ProgramNotifyDeliveryRepository;
use App\Repositories\ProgramRepository;
use App\Repositories\SongRepository;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserOpenMenuRepository;
use App\Repositories\UserRepository;
use App\Services\AchievementService;
use App\Services\ProgramDeliveryService;
use App\Services\ProgramMessageBuilder;
use App\Telegram\InteractiveMenuService;
use App\Telegram\TelegramOutbound;
use App\Text\TextRepository;

final class ProgramTestDepsFactory
{
    public static function fileRepository(\PDO $pdo, ProgramRepository $programs): ProgramFileRepository
    {
        return new ProgramFileRepository($pdo, $programs);
    }

    public static function messages(
        TextRepository $texts,
        ProgramRepository $programs,
        ProgramFileRepository $files,
    ): ProgramMessageBuilder {
        return new ProgramMessageBuilder($texts, $programs, $files);
    }

    public static function messagesForPdo(TextRepository $texts, ProgramRepository $programs, \PDO $pdo): ProgramMessageBuilder
    {
        return self::messages($texts, $programs, self::fileRepository($pdo, $programs));
    }

    public static function delivery(
        Config $config,
        UserRepository $users,
        ProgramRepository $programs,
        ProgramMessageBuilder $messages,
        TextRepository $texts,
        TelegramOutbound $outbound,
        \PDO $pdo,
    ): ProgramDeliveryService {
        return new ProgramDeliveryService(
            $config,
            $users,
            $programs,
            $messages,
            $texts,
            $outbound,
            new ProgramNotifyDeliveryRepository($pdo),
        );
    }

    public static function deps(
        Config $config,
        \PDO $pdo,
        TextRepository $texts,
        UserRepository $users,
        UserFlowRepository $flows,
        ProgramRepository $programs,
        SongRepository $songs,
        TelegramOutbound $outbound,
        AchievementService $achievements,
    ): ProgramDeps {
        $files = self::fileRepository($pdo, $programs);
        $messages = self::messages($texts, $programs, $files);
        $interactive = new InteractiveMenuService(new UserOpenMenuRepository($pdo));

        return new ProgramDeps(
            $config,
            $users,
            $flows,
            $programs,
            $files,
            $songs,
            $messages,
            self::delivery($config, $users, $programs, $messages, $texts, $outbound, $pdo),
            $texts,
            $interactive,
            $achievements,
        );
    }
}