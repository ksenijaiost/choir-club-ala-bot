<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Config;
use App\Repositories\BroadcastRepository;
use App\Repositories\AttendanceMarkRepository;
use App\Repositories\DayBeforeReminderDeliveryRepository;
use App\Repositories\RehearsalRsvpNudgeRepository;
use App\Repositories\RehearsalRsvpRepository;
use App\Repositories\CheckInSessionRepository;
use App\Repositories\BlockEventRepository;
use App\Repositories\MemberEventRepository;
use App\Repositories\ChoirInfoRepository;
use App\Repositories\ChoirFactRepository;
use App\Repositories\ChoirFactSeenRepository;
use App\Repositories\BotSettingsRepository;
use App\Repositories\MaterialRepository;
use App\Repositories\MemeRepository;
use App\Repositories\PaymentRecordRepository;
use App\Repositories\ProgramRepository;
use App\Repositories\ErrorReportRepository;
use App\Repositories\RegistrationRepository;
use App\Repositories\SongRepository;
use App\Repositories\RehearsalRepository;
use App\Repositories\ScheduleTemplateRepository;
use App\Repositories\UsageStatsRepository;
use App\Repositories\UserActionRepository;
use App\Repositories\JobDeliveryRepository;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserIntroSeenRepository;
use App\Repositories\UserIntroViewerStateRepository;
use App\Repositories\UserOpenMenuRepository;
use App\Repositories\UserProfilePhotoRepository;
use App\Repositories\UserRepository;
use App\Services\StatsPresenter;
use App\Services\UsageSectionResolver;
use App\Services\UserActionRecorder;
use App\Telegram\UserActionMiddleware;
use App\Services\AccessControl;
use App\Services\AdminChatResolver;
use App\Services\ErrorReportService;
use App\Services\UserRolePresenter;
use App\Services\AttendanceConductorNotifier;
use App\Services\AttendanceDiscipline;
use App\Services\AttendanceHistoryPresenter;
use App\Services\AttendanceMessageFactory;
use App\Services\AttendanceService;
use App\Services\ConsecutiveUnexcusedRecalculator;
use App\Services\RehearsalRsvpNudgeService;
use App\Services\RehearsalRsvpStatusPresenter;
use App\Services\RehearsalRsvpStatusService;
use App\Services\BotBlockedPresenter;
use App\Services\BotBlockedService;
use App\Services\BroadcastDeliveryService;
use App\Services\BroadcastKeyboardBuilder;
use App\Services\BroadcastMessageComposer;
use App\Services\BroadcastStatusPresenter;
use App\Services\MaterialNotificationService;
use App\Services\MemeService;
use App\Services\MaterialsService;
use App\Services\SongDeliveryService;
use App\Services\MemberBlockService;
use App\Services\MemberExclusionService;
use App\Services\NotificationRecipientResolver;
use App\Services\PaymentReminderTextService;
use App\Services\ProgramDeliveryService;
use App\Services\ProgramMessageBuilder;
use App\Services\PaymentTexts;
use App\Services\IntroDayService;
use App\Services\ChoirMemberSearchService;
use App\Services\ChoirFactPickerService;
use App\Services\ParticipantListService;
use App\Services\ProfileBirthdayFormatter;
use App\Services\ProfileCardService;
use App\Services\ProfileSummaryPresenter;
use App\Services\VoicePartMultiKeyboard;
use App\Services\ScheduleBroadcastService;
use App\Services\ScheduleGenerator;
use App\Services\SchedulePresenter;
use App\Telegram\InteractiveMenuService;
use App\Telegram\NutgramMemeMediaOutbound;
use App\Telegram\NutgramOutbound;
use App\Telegram\TrackingTelegramOutbound;
use App\Text\TextRepository;
use SergiX44\Nutgram\Nutgram;

final class HandlerRegistry
{
    public static function register(
        Nutgram $bot,
        TextRepository $texts,
        Config $config,
        \PDO $pdo,
        ?ErrorReportService $errorReports = null,
    ): void {
        $users = new UserRepository($pdo);
        $registrations = new RegistrationRepository($pdo);
        $blockEvents = new BlockEventRepository($pdo);
        $blockService = new MemberBlockService($users, $blockEvents);
        $settings = new BotSettingsRepository($pdo);
        $adminChatResolver = new AdminChatResolver($settings, $config);
        $access = new AccessControl($config, $adminChatResolver);

        $templates = new ScheduleTemplateRepository($pdo);
        $rehearsals = new RehearsalRepository($pdo);
        $flows = new UserFlowRepository($pdo);
        $interactiveMenus = new InteractiveMenuService(new UserOpenMenuRepository($pdo));
        $userActions = new UserActionRepository($pdo);
        $errorReports ??= new ErrorReportService(
            new ErrorReportRepository($pdo),
            $userActions,
            $users,
            $texts,
            $config,
            $adminChatResolver,
        );
        $usageStats = new UsageStatsRepository($pdo);
        $usageSections = new UsageSectionResolver($texts);
        UserActionMiddleware::register($bot, new UserActionRecorder(
            $userActions,
            $texts,
            $flows,
            $usageStats,
            $usageSections,
            $config,
        ));
        $statsPresenter = new StatsPresenter($usageStats, $texts, $config);
        $generator = new ScheduleGenerator($templates, $rehearsals, $settings);
        $presenter = new SchedulePresenter($rehearsals, $texts);
        $broadcast = new ScheduleBroadcastService($users, $texts);

        $schedule = new ScheduleDeps(
            $config,
            $templates,
            $rehearsals,
            $flows,
            $settings,
            $generator,
            $presenter,
            $broadcast,
            $users,
            $texts,
            $interactiveMenus,
        );

        $marks = new AttendanceMarkRepository($pdo);
        $botBlocked = new BotBlockedService($users);
        $botBlockedPresenter = new BotBlockedPresenter($texts, $config);
        $outbound = new TrackingTelegramOutbound(new NutgramOutbound($bot), $botBlocked);
        $memeRepo = new MemeRepository($pdo);
        $memeMedia = new NutgramMemeMediaOutbound($bot);
        $memes = new MemeService($memeRepo, $memeMedia, $outbound);
        $memeDaySettings = new \App\Services\MemeDaySettingsService($settings, $texts);
        $recipients = new NotificationRecipientResolver($config, $users);
        $recalculator = new ConsecutiveUnexcusedRecalculator($marks, $users);
        $discipline = new AttendanceDiscipline($users, $texts, $recipients, $outbound, $blockService, $memes);
        $streakAwards = new \App\Repositories\UserStreakAwardRepository($pdo);
        $streak = new \App\Services\AttendanceStreakService($marks, $users, $streakAwards, $texts, $recipients, $outbound, $memes);
        $programRepo = new ProgramRepository($pdo);
        $payments = new PaymentRecordRepository($pdo);
        $achievements = new \App\Services\AchievementService(
            new \App\Repositories\UserAchievementRepository($pdo),
            $texts,
            $outbound,
            $marks,
            new DayBeforeReminderDeliveryRepository($pdo),
            $programRepo,
            $payments,
            $settings,
            new \App\Repositories\UserDailyMemeViewRepository($pdo),
            $users,
            $profilePhotos = new UserProfilePhotoRepository($pdo),
        );
        $dailyMeme = new \App\Services\DailyMemeService(
            $config,
            $memeRepo,
            new \App\Repositories\UserDailyMemeRepository($pdo),
            $memeMedia,
            $texts,
            $memeDaySettings,
            new \App\Repositories\UserDailyMemeViewRepository($pdo),
            $achievements,
            $users,
        );
        $memeDeps = new MemeDeps($config, $users, $flows, $memeRepo, $texts, $interactiveMenus, $memes, $dailyMeme, $memeDaySettings);
        $attendanceService = new AttendanceService($marks, $users, $discipline, $recalculator, $streak, $achievements);
        $conductorNotifier = new AttendanceConductorNotifier($recipients, $texts, $outbound);
        $paymentTexts = new PaymentTexts($texts);
        $paymentDeps = new PaymentDeps(
            $config,
            $users,
            $payments,
            $paymentTexts,
            $recipients,
            $texts,
            $settings,
            $flows,
            new PaymentReminderTextService($settings, $texts, $paymentTexts),
            $interactiveMenus,
            $achievements,
        );

        $songRepo = new SongRepository($pdo);
        $materialRepo = new MaterialRepository($pdo);
        $materialsService = new MaterialsService($materialRepo, $songRepo, $texts);
        $materials = new MaterialsDeps(
            $config,
            $users,
            $flows,
            $songRepo,
            $materialRepo,
            $materialsService,
            new SongDeliveryService($materialRepo, $songRepo, $texts, $materialsService),
            new MaterialNotificationService($config, $users, $texts, $materialsService, $outbound),
            $texts,
            $interactiveMenus,
            $achievements,
        );

        $rolePresenter = new UserRolePresenter($texts);
        $adminHistory = new AdminHistoryContext(
            $config,
            $users,
            $marks,
            $payments,
            $texts,
            new AttendanceHistoryPresenter($texts),
            new PaymentTexts($texts),
            $rolePresenter,
            $interactiveMenus,
        );

        $adminChat = new AdminChatDeps($config, $settings, $adminChatResolver, $flows, $texts, $interactiveMenus);

        $broadcastRepo = new BroadcastRepository($pdo);
        $broadcastKeyboards = new BroadcastKeyboardBuilder($texts);
        $broadcastComposer = new BroadcastMessageComposer($texts, $rolePresenter);
        $broadcastDelivery = new BroadcastDeliveryService(
            $config,
            $users,
            $broadcastRepo,
            $texts,
            $rolePresenter,
            $broadcastKeyboards,
            $outbound,
            $broadcastComposer,
        );
        $broadcastStatus = new BroadcastStatusPresenter($texts, $broadcastRepo, $users);
        $broadcast = new BroadcastDeps(
            $config,
            $users,
            $broadcastRepo,
            $flows,
            $texts,
            $interactiveMenus,
            $broadcastDelivery,
            $broadcastComposer,
            $broadcastStatus,
            $broadcastKeyboards,
            $rolePresenter,
            $outbound,
        );

        $programFileRepo = new \App\Repositories\ProgramFileRepository($pdo, $programRepo);
        $programMessages = new ProgramMessageBuilder($texts, $programRepo, $programFileRepo);
        $programNotifyDeliveries = new \App\Repositories\ProgramNotifyDeliveryRepository($pdo);
        $programDelivery = new ProgramDeliveryService(
            $config,
            $users,
            $programRepo,
            $programMessages,
            $texts,
            $outbound,
            $programNotifyDeliveries,
        );
        $programDeps = new ProgramDeps(
            $config,
            $users,
            $flows,
            $programRepo,
            $programFileRepo,
            $songRepo,
            $programMessages,
            $programDelivery,
            $texts,
            $interactiveMenus,
            $achievements,
        );

        $rsvpRepo = new RehearsalRsvpRepository($pdo);
        $dayBeforeDeliveries = new DayBeforeReminderDeliveryRepository($pdo);
        $rsvpNudgeRepo = new RehearsalRsvpNudgeRepository($pdo);
        $messageFactory = new AttendanceMessageFactory($texts);
        $rsvpNudge = new RehearsalRsvpNudgeService(
            $rsvpNudgeRepo,
            $rsvpRepo,
            $dayBeforeDeliveries,
            $rehearsals,
            $users,
            $messageFactory,
            $outbound,
        );

        $partBattle = new \App\Services\PartBattleService(
            $rehearsals,
            $users,
            $marks,
            $texts,
            $paymentTexts,
        );
        $programRepoForWrapped = $programRepo;
        $wrapped = new \App\Services\ChoirWrappedService(
            $rehearsals,
            $users,
            $marks,
            $streakAwards,
            new \App\Repositories\UserAchievementRepository($pdo),
            $programRepoForWrapped,
            $partBattle,
            $texts,
            $paymentTexts,
        );

        $attendance = new AttendanceDeps(
            $config,
            $users,
            $rehearsals,
            $marks,
            $flows,
            $attendanceService,
            $messageFactory,
            $conductorNotifier,
            $recalculator,
            new AttendanceHistoryPresenter($texts),
            $texts,
            new CheckInSessionRepository($pdo),
            $interactiveMenus,
            $rsvpRepo,
            $dayBeforeDeliveries,
            new RehearsalRsvpStatusService($rsvpRepo, $dayBeforeDeliveries, $marks),
            new RehearsalRsvpStatusPresenter($texts),
            $rsvpNudge,
            $streak,
            $achievements,
            $partBattle,
            $wrapped,
            $memes,
        );

        $memberEvents = new MemberEventRepository($pdo);
        $memberExclusion = new MemberExclusionService(
            $users,
            $memberEvents,
            new BroadcastRepository($pdo),
            $programRepo,
            $materialRepo,
            $profilePhotos,
        );
        $introSeen = new UserIntroSeenRepository($pdo);
        $introViewerState = new UserIntroViewerStateRepository($pdo);
        $profileBirthdays = new ProfileBirthdayFormatter($texts);
        $profileCards = new ProfileCardService($config, $texts, $rolePresenter, $profileBirthdays, $profilePhotos);
        $profileSummary = new ProfileSummaryPresenter($texts, $users, $profileBirthdays, $profilePhotos);
        $jobDeliveries = new JobDeliveryRepository($pdo);
        $introDay = new IntroDayService($users, $introSeen, $introViewerState);
        $participantLists = new ParticipantListService($users, $texts);
        $partMultiKeyboard = new VoicePartMultiKeyboard($texts);
        $profileIntro = new ProfileIntroDeps(
            $config,
            $users,
            $flows,
            $profilePhotos,
            $texts,
            $interactiveMenus,
            $access,
            $profileBirthdays,
            $profileCards,
            $introDay,
            $participantLists,
            $partMultiKeyboard,
            $rolePresenter,
            $profileSummary,
            $jobDeliveries,
            $achievements,
        );

        $choirInfoRepo = new ChoirInfoRepository($pdo);
        $choirFactsRepo = new ChoirFactRepository($pdo);
        $choirFactSeenRepo = new ChoirFactSeenRepository($pdo);
        $choirSection = new ChoirSectionDeps(
            $profileIntro,
            $choirInfoRepo,
            $choirFactsRepo,
            $choirFactSeenRepo,
            new ChoirMemberSearchService($users, $texts),
            new ChoirFactPickerService($choirFactsRepo, $choirFactSeenRepo),
            $userActions,
        );

        MyChatMemberHandler::register($bot, $botBlocked);

        CallbackQueryHandler::register(
            $bot,
            $texts,
            $config,
            $users,
            $registrations,
            $access,
            $blockService,
            $memberExclusion,
            $userActions,
            $schedule,
            $attendance,
            $paymentDeps,
            $materials,
            $adminHistory,
            $adminChat,
            $broadcast,
            $programDeps,
            $interactiveMenus,
            $errorReports,
            $statsPresenter,
            $memeDeps,
            $profileIntro,
            $choirSection,
            $botBlocked,
            $botBlockedPresenter,
        );
        MaterialsAdminChatHandler::register($bot, $texts, $access, $materials, $programDeps, $broadcast, $memeDeps, $schedule);
        MemesChatHandler::register($bot, $memeDeps, $access, $users);
        MemeMessageHandler::register($bot, $memeDeps, $access);
        MemeCommandHandler::register($bot, $memeDeps, $access, $users);
        ChatIdCommandHandler::register($bot, $texts, $access, $users);
        DailyMemeCommandHandler::register($bot, $texts, $users, $dailyMeme);
        IntroDayHandler::register($bot, $profileIntro);
        ChoirSectionHandler::register($bot, $choirSection);
        ChoirInfoAdminHandler::register($bot, $choirSection);
        ProfilePhotoMessageHandler::register($bot, $profileIntro, $programDeps);
        ParticipantListsCommandHandler::register($bot, $profileIntro, $access, $users);
        MemeDaySettingsAdminHandler::register($bot, $memeDeps, $access);
        AdminChatCommandHandler::register($bot, $texts, $access, $users, $songRepo, $materialRepo, $materials, $programRepo, $programDelivery);
        ErrorReportHandler::register($bot, $texts, $users, $access, $flows, $errorReports);
        StartHandler::register($bot, $texts, $users, $access, $interactiveMenus, $botBlocked);
        ConductorAdminHandler::register($bot, $texts, $users, $access, $interactiveMenus);
        HelpersAdminHandler::register($bot, $texts, $users, $access, $interactiveMenus);
        MembersAdminHandler::register(
            $bot,
            $texts,
            $config,
            $users,
            $access,
            $blockService,
            $memberExclusion,
            $userActions,
            $interactiveMenus,
            $botBlockedPresenter,
        );
        BroadcastCommandHandler::register($bot, $broadcast, $access, $users);
        RehearsalRsvpCommandHandler::register($bot, $attendance, $access, $users);
        StatsCommandHandler::register($bot, $texts, $users, $access, $statsPresenter);
        PrivateMenuCommandHandler::register(
            $bot,
            $texts,
            $users,
            $access,
            $schedule,
            $attendance,
            $paymentDeps,
            $materials,
            $adminHistory,
            $adminChat,
            $broadcast,
            $programDeps,
            $memeDeps,
            $profileIntro,
            $choirSection,
        );
        ProgramCommandHandler::register($bot, $programDeps, $access, $users);
        ScheduleCommandHandler::register($bot, $schedule, $access, $users);
        MessageHandler::register($bot, $texts, $users, $access, $schedule, $attendance, $paymentDeps, $materials, $adminHistory, $adminChat, $broadcast, $programDeps, $errorReports, $memeDeps, $profileIntro, $choirSection, $botBlocked);
    }
}
