<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\SecretAchievements;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Handlers\IntroDayHandler;
use App\Handlers\ProfileExtendedHandler;
use App\Handlers\ProfileIntroDeps;
use App\Repositories\BotSettingsRepository;
use App\Repositories\JobDeliveryRepository;
use App\Repositories\MemeRepository;
use App\Repositories\UserAchievementRepository;
use App\Repositories\UserDailyMemeRepository;
use App\Repositories\UserDailyMemeViewRepository;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserIntroSeenRepository;
use App\Repositories\UserIntroViewerStateRepository;
use App\Repositories\UserOpenMenuRepository;
use App\Repositories\UserProfilePhotoRepository;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Services\DailyMemeService;
use App\Services\IntroDayService;
use App\Services\MemeDaySettingsService;
use App\Services\ParticipantListService;
use App\Services\ProfileBirthdayFormatter;
use App\Services\ProfileCardService;
use App\Services\ProfileSummaryPresenter;
use App\Services\UserRolePresenter;
use App\Services\VoicePartMultiKeyboard;
use App\Telegram\InteractiveMenuService;
use App\Tests\Support\AchievementServiceFactory;
use App\Tests\Support\RecordingMemeMediaOutbound;
use App\Text\TextRepository;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Media\PhotoSize;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

final class SecretMemologAndTinderTest extends TestCase
{
    public function testMigration036(): void
    {
        $pdo = $this->pdo();
        $pdo->query('SELECT 1 FROM user_daily_meme_views LIMIT 0');
        $columns = [];
        foreach ($pdo->query('PRAGMA table_info(users)') as $row) {
            $columns[] = (string) $row['name'];
        }
        self::assertContains('intro_all_viewed_at', $columns);
        self::assertFileExists(dirname(__DIR__) . '/migrations/mysql/036_meme_views_and_intro_all.sql');
        $mysql = (string) file_get_contents(dirname(__DIR__) . '/migrations/mysql/036_meme_views_and_intro_all.sql');
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS user_daily_meme_views', $mysql);
        self::assertStringContainsString('ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', $mysql);
        self::assertStringContainsString('intro_all_viewed_at', $mysql);
    }

    public function testMigration037DeletesFutureRehearsalsAndBackfillsIntro(): void
    {
        $sqlitePath = dirname(__DIR__) . '/migrations/sqlite/037_cleanup_future_rehearsals_and_intro_backfill.sql';
        $mysqlPath = dirname(__DIR__) . '/migrations/mysql/037_cleanup_future_rehearsals_and_intro_backfill.sql';
        self::assertFileExists($sqlitePath);
        self::assertFileExists($mysqlPath);
        $sqliteSql = (string) file_get_contents($sqlitePath);
        $mysqlSql = (string) file_get_contents($mysqlPath);
        self::assertStringContainsString("DELETE FROM rehearsals WHERE starts_at >= '2026-12-25 00:00:00';", $sqliteSql);
        self::assertStringContainsString("DELETE FROM rehearsals WHERE starts_at >= '2026-12-25 00:00:00';", $mysqlSql);
        self::assertStringContainsString('viewer_user_id', $sqliteSql);
        self::assertStringContainsString('INNER JOIN user_intro_viewer_state s ON s.viewer_user_id = u.id', $mysqlSql);
        self::assertStringContainsString('all_complete_notice_shown = 1', $mysqlSql);

        $pdo = $this->pdo();
        $users = new UserRepository($pdo);
        $viewerId = $users->create(901, 'Зритель', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $pdo->prepare(
            'INSERT INTO rehearsals (template_id, starts_at, ends_at, address, status) VALUES (NULL, ?, ?, ?, ?)',
        )->execute(['2026-12-24 19:00:00', '2026-12-24 21:00:00', 'зал', 'scheduled']);
        $pdo->prepare(
            'INSERT INTO rehearsals (template_id, starts_at, ends_at, address, status) VALUES (NULL, ?, ?, ?, ?)',
        )->execute(['2026-12-25 19:00:00', '2026-12-25 21:00:00', 'зал', 'scheduled']);
        $pdo->prepare(
            'INSERT INTO user_intro_viewer_state (viewer_user_id, all_complete_notice_shown) VALUES (?, 1)',
        )->execute([$viewerId]);

        foreach (Migrator::splitSql($sqliteSql) as $statement) {
            $pdo->exec($statement);
        }

        $starts = $pdo->query('SELECT starts_at FROM rehearsals ORDER BY starts_at')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['2026-12-24 19:00:00'], $starts);
        $fresh = $users->findById($viewerId);
        self::assertNotNull($fresh);
        self::assertNotEmpty($fresh['intro_all_viewed_at'] ?? null);
    }

    public function testTinderChiefAwardedOnLaterIntroOpenAfterNoticeAlreadyShown(): void
    {
        $config = $this->config();
        $pdo = Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $flows = new UserFlowRepository($pdo);
        $photos = new UserProfilePhotoRepository($pdo);
        $seen = new UserIntroSeenRepository($pdo);
        $viewerState = new UserIntroViewerStateRepository($pdo);
        $tg = 80_301;
        $viewerId = $users->create($tg, 'Я', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $otherId = $users->create($tg + 1, 'Другой', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);
        $otherTwoId = $users->create($tg + 2, 'Ещё', 'alto_1', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->updateRealName($otherId, 'Анна', 'А');
        $users->updateRealName($otherTwoId, 'Борис', 'Б');

        $achievements = AchievementServiceFactory::make($config, $pdo, $texts);
        $deps = $this->profileDeps($config, $pdo, $texts, $users, $flows, $photos, $achievements);

        $flows->set($tg, ProfileExtendedHandler::FLOW_REAL_NAME, []);
        ProfileExtendedHandler::handleFlowMessage(Nutgram::fake(), $deps, $tg, 'Иван Петров');
        $flows->set($tg, ProfileExtendedHandler::FLOW_BIRTHDAY, []);
        ProfileExtendedHandler::handleFlowMessage(Nutgram::fake(), $deps, $tg, '15.03');
        $flows->set($tg, ProfileExtendedHandler::FLOW_ABOUT, []);
        ProfileExtendedHandler::handleFlowMessage(Nutgram::fake(), $deps, $tg, 'Люблю хор');
        $flows->set($tg, ProfileExtendedHandler::FLOW_PHOTOS, []);
        $photo = new PhotoSize();
        $photo->file_id = 'ph1';
        $photo->file_unique_id = 'phu1';
        $message = new Message();
        $message->photo = [$photo];
        ProfileExtendedHandler::handlePhotoMessage(Nutgram::fake(), $deps, $message, $tg);

        $seen->markSeen($viewerId, $otherId);
        $seen->markSeen($viewerId, $otherTwoId);
        $viewerState->setLastShown($viewerId, $otherTwoId);
        $viewerState->setAllCompleteNoticeShown($viewerId, true);
        $pdo->prepare('UPDATE users SET intro_all_viewed_at = NULL WHERE id = ?')->execute([$viewerId]);

        $awards = new UserAchievementRepository($pdo);
        self::assertFalse($awards->hasAward($viewerId, SecretAchievements::TINDER_CHIEF));

        $viewer = $users->findByTelegramId($tg);
        self::assertNotNull($viewer);
        IntroDayHandler::deliver(Nutgram::fake(), $deps, $viewer);
        self::assertTrue($awards->hasAward($viewerId, SecretAchievements::TINDER_CHIEF));
        $fresh = $users->findById($viewerId);
        self::assertNotNull($fresh);
        self::assertNotEmpty($fresh['intro_all_viewed_at'] ?? null);

        IntroDayHandler::deliver(Nutgram::fake(), $deps, $fresh);
        $count = $pdo->prepare('SELECT COUNT(*) FROM user_achievements WHERE user_id = ? AND code = ?');
        $count->execute([$viewerId, SecretAchievements::TINDER_CHIEF]);
        self::assertSame(1, (int) $count->fetchColumn());
    }

    public function testMemologSevenDayStreakAndSkipResets(): void
    {
        $pdo = $this->pdo();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $uid = $users->create(701, 'Мем', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $repo = new MemeRepository($pdo);
        $repo->createDailyIfNew('p1', 'u1', 'photo', null);
        $views = new UserDailyMemeViewRepository($pdo);
        $awards = new UserAchievementRepository($pdo);

        for ($day = 1; $day <= 6; $day++) {
            $config = $this->config(sprintf('2026-08-%02dT12:00:00+05:00', $day));
            $this->deliver($config, $pdo, $texts, $uid, 701);
        }
        $member = $users->findById($uid);
        self::assertNotNull($member);
        self::assertFalse($awards->hasAward($uid, SecretAchievements::MEMOLOG));

        $config = $this->config('2026-08-08T12:00:00+05:00');
        $this->deliver($config, $pdo, $texts, $uid, 701);
        self::assertFalse($awards->hasAward($uid, SecretAchievements::MEMOLOG));

        for ($day = 9; $day <= 15; $day++) {
            $config = $this->config(sprintf('2026-08-%02dT12:00:00+05:00', $day));
            $this->deliver($config, $pdo, $texts, $uid, 701);
        }
        self::assertTrue($awards->hasAward($uid, SecretAchievements::MEMOLOG));

        $before = count($views->listDatesForUser($uid));
        $this->deliver($this->config('2026-08-15T18:00:00+05:00'), $pdo, $texts, $uid, 701);
        self::assertCount($before, $views->listDatesForUser($uid));
        self::assertTrue($awards->hasAward($uid, SecretAchievements::MEMOLOG));
    }

    public function testMemologSurvivesMemeDeletion(): void
    {
        $pdo = $this->pdo();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $uid = $users->create(702, 'Мем', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $repo = new MemeRepository($pdo);
        $first = $repo->createDailyIfNew('p1', 'u1', 'photo', null);
        $repo->createDailyIfNew('p2', 'u2', 'photo', null);
        self::assertNotNull($first);

        for ($day = 1; $day <= 6; $day++) {
            $this->deliver($this->config(sprintf('2026-09-%02dT12:00:00+05:00', $day)), $pdo, $texts, $uid, 702);
        }
        $repo->deleteById($first);
        $this->deliver($this->config('2026-09-07T12:00:00+05:00'), $pdo, $texts, $uid, 702);

        $awards = new UserAchievementRepository($pdo);
        self::assertTrue($awards->hasAward($uid, SecretAchievements::MEMOLOG));
    }

    public function testTinderChiefBothOrdersAndIncompleteProfile(): void
    {
        $awards = null;
        $this->runTinderCase(true, true);
        $this->runTinderCase(false, true);
        $this->runTinderCase(true, false);
    }

    private function runTinderCase(bool $profileFirst, bool $complete): void
    {
        $config = $this->config();
        $pdo = Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $flows = new UserFlowRepository($pdo);
        $photos = new UserProfilePhotoRepository($pdo);
        $tg = 80_000 + ($profileFirst ? 1 : 2) + ($complete ? 10 : 20);
        $viewerId = $users->create($tg, 'Я', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $otherId = $users->create($tg + 100, 'Другой', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);
        $otherTwoId = $users->create($tg + 200, 'Ещё', 'alto_1', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->updateRealName($otherId, 'Анна', 'А');
        $users->updateRealName($otherTwoId, 'Борис', 'Б');

        $achievements = AchievementServiceFactory::make($config, $pdo, $texts);
        $deps = $this->profileDeps($config, $pdo, $texts, $users, $flows, $photos, $achievements);

        $fill = function () use ($users, $photos, $flows, $deps, $tg, $viewerId, $complete): void {
            $flows->set($tg, ProfileExtendedHandler::FLOW_REAL_NAME, []);
            ProfileExtendedHandler::handleFlowMessage(Nutgram::fake(), $deps, $tg, 'Иван Петров');
            $flows->set($tg, ProfileExtendedHandler::FLOW_BIRTHDAY, []);
            ProfileExtendedHandler::handleFlowMessage(Nutgram::fake(), $deps, $tg, '15.03');
            if ($complete) {
                $flows->set($tg, ProfileExtendedHandler::FLOW_ABOUT, []);
                ProfileExtendedHandler::handleFlowMessage(Nutgram::fake(), $deps, $tg, 'Люблю хор');
                $flows->set($tg, ProfileExtendedHandler::FLOW_PHOTOS, []);
                $photo = new PhotoSize();
                $photo->file_id = 'ph1';
                $photo->file_unique_id = 'phu1';
                $message = new Message();
                $message->photo = [$photo];
                ProfileExtendedHandler::handlePhotoMessage(Nutgram::fake(), $deps, $message, $tg);
            }
        };

        $viewAll = function () use ($deps, $users, $tg, $viewerId): void {
            for ($i = 0; $i < 5; $i++) {
                $viewer = $users->findByTelegramId($tg);
                self::assertNotNull($viewer);
                IntroDayHandler::deliver(Nutgram::fake(), $deps, $viewer);
                $fresh = $users->findById($viewerId);
                if ($fresh !== null && trim((string) ($fresh['intro_all_viewed_at'] ?? '')) !== '') {
                    return;
                }
            }
            self::fail('all intro profiles were not marked viewed');
        };

        if ($profileFirst) {
            $fill();
            $viewAll();
        } else {
            $viewAll();
            $fill();
        }

        $awards = new UserAchievementRepository($pdo);
        if ($complete) {
            self::assertTrue($awards->hasAward($viewerId, SecretAchievements::TINDER_CHIEF));
            $fresh = $users->findById($viewerId);
            self::assertNotNull($fresh);
            self::assertNotEmpty($fresh['intro_all_viewed_at'] ?? null);
        } else {
            self::assertFalse($awards->hasAward($viewerId, SecretAchievements::TINDER_CHIEF));
        }
    }

    private function deliver(Config $config, \PDO $pdo, TextRepository $texts, int $userId, int $chatId): void
    {
        $settings = new MemeDaySettingsService(new BotSettingsRepository($pdo), $texts);
        $settings->setEnabled(true);
        $service = new DailyMemeService(
            $config,
            new MemeRepository($pdo),
            new UserDailyMemeRepository($pdo),
            new RecordingMemeMediaOutbound(),
            $texts,
            $settings,
            new UserDailyMemeViewRepository($pdo),
            AchievementServiceFactory::make($config, $pdo, $texts),
            new UserRepository($pdo),
        );
        self::assertSame('sent', $service->deliver($chatId, $userId));
    }

    private function profileDeps(
        Config $config,
        \PDO $pdo,
        TextRepository $texts,
        UserRepository $users,
        UserFlowRepository $flows,
        UserProfilePhotoRepository $photos,
        \App\Services\AchievementService $achievements,
    ): ProfileIntroDeps {
        $access = new AccessControl($config);
        $roles = new UserRolePresenter($texts);
        $birthdays = new ProfileBirthdayFormatter($texts);
        $cards = new ProfileCardService($config, $texts, $roles, $birthdays, $photos);
        $seen = new UserIntroSeenRepository($pdo);
        $viewerState = new UserIntroViewerStateRepository($pdo);
        $summary = new ProfileSummaryPresenter($texts, $users, $birthdays, $photos);

        return new ProfileIntroDeps(
            $config,
            $users,
            $flows,
            $photos,
            $texts,
            new InteractiveMenuService(new UserOpenMenuRepository($pdo)),
            $access,
            $birthdays,
            $cards,
            new IntroDayService($users, $seen, $viewerState),
            new ParticipantListService($users, $texts),
            new VoicePartMultiKeyboard($texts),
            $roles,
            $summary,
            new JobDeliveryRepository($pdo),
            $achievements,
        );
    }

    private function pdo(): \PDO
    {
        $pdo = Connection::make($this->config());
        (new Migrator($pdo, 'sqlite'))->migrate();

        return $pdo;
    }

    private function config(?string $fakeNow = null): Config
    {
        return new Config(
            botToken: 't',
            ownerTelegramId: '1',
            conductorTelegramId: '',
            adminChatId: '',
            dbConnection: 'sqlite',
            dbHost: '',
            dbPort: '',
            dbDatabase: ':memory:',
            dbUsername: '',
            dbPassword: '',
            timezone: 'Asia/Almaty',
            webhookSecret: 's',
            adminPagesKey: 'k',
            webhookUrl: '',
            fakeNow: $fakeNow,
        );
    }
}
