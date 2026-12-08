<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Domain\VoicePart;
use App\Handlers\ProfileExtendedHandler;
use App\Handlers\ProfileIntroDeps;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserIntroSeenRepository;
use App\Repositories\UserIntroViewerStateRepository;
use App\Repositories\UserOpenMenuRepository;
use App\Repositories\UserProfilePhotoRepository;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Services\IntroDayService;
use App\Services\ParticipantListService;
use App\Services\ProfileBirthdayFormatter;
use App\Services\ProfileCardService;
use App\Services\UserRolePresenter;
use App\Services\VoicePartMultiKeyboard;
use App\Telegram\InteractiveMenuService;
use App\Text\TextRepository;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;

final class MemberIntroTest extends TestCase
{
    public function testMigration029AddsProfileAndIntroTables(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();

        $columns = [];
        foreach ($pdo->query('PRAGMA table_info(users)') as $row) {
            $columns[] = (string) $row['name'];
        }
        foreach ([
            'real_first_name',
            'real_last_name',
            'birth_day',
            'birth_month',
            'birth_year',
            'about_text',
        ] as $col) {
            self::assertContains($col, $columns, 'users.' . $col);
        }

        $pdo->query('SELECT 1 FROM user_profile_photos LIMIT 0');
        $pdo->query('SELECT 1 FROM user_intro_seen LIMIT 0');
        $pdo->query('SELECT 1 FROM user_intro_viewer_state LIMIT 0');
    }

    public function testRealNameFlowSavesFirstAndLast(): void
    {
        $deps = $this->makeDeps();
        $uid = $deps->users->create(99_001, 'Ник', 'soprano_1', UserRole::MEMBER, UserStatus::ACTIVE);
        $deps->flows->set(99_001, ProfileExtendedHandler::FLOW_REAL_NAME, []);

        $bot = Nutgram::fake();
        ProfileExtendedHandler::handleFlowMessage($bot, $deps, 99_001, 'Анна Иванова');

        $user = $deps->users->findById($uid);
        self::assertNotNull($user);
        self::assertSame('Анна', $user['real_first_name']);
        self::assertSame('Иванова', $user['real_last_name']);
        self::assertNull($deps->flows->get(99_001));
    }

    public function testBirthdayParsing(): void
    {
        $deps = $this->makeDeps();
        $fmt = $deps->birthdays;
        $year = 2026;

        self::assertSame(['day' => 29, 'month' => 2, 'year' => null], $fmt->parseInput('29.02', $year));
        self::assertSame(['day' => 12, 'month' => 3, 'year' => 1995], $fmt->parseInput('12.03.1995', $year));
        self::assertNull($fmt->parseInput('31.02.2000', $year));
        self::assertNull($fmt->parseInput('12.03.1919', $year));
        self::assertNull($fmt->parseInput('12.03.2027', $year));
    }

    public function testAboutStoresHtmlFromEntities(): void
    {
        $deps = $this->makeDeps();
        $uid = $deps->users->create(99_002, 'Ник', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $deps->flows->set(99_002, ProfileExtendedHandler::FLOW_ABOUT, []);

        $html = '<b>привет</b>';
        $bot = Nutgram::fake();
        ProfileExtendedHandler::handleFlowMessage($bot, $deps, 99_002, 'привет', $html);

        $user = $deps->users->findById($uid);
        self::assertSame($html, $user['about_text'] ?? null);
    }

    public function testProfilePhotosLimitAndClear(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $photos = new UserProfilePhotoRepository($pdo);
        $users = new UserRepository($pdo);
        $uid = $users->create(99_003, 'Фото', 'alto_1', UserRole::MEMBER, UserStatus::ACTIVE);

        self::assertSame(1, $photos->addPhoto($uid, 'f1'));
        self::assertSame(2, $photos->addPhoto($uid, 'f2'));
        self::assertSame(3, $photos->addPhoto($uid, 'f3'));
        self::assertNull($photos->addPhoto($uid, 'f4'));
        self::assertSame(3, $photos->countForUser($uid));

        $photos->deleteAllForUser($uid);
        self::assertSame(0, $photos->countForUser($uid));
    }

    public function testProfileCardEscapesUserContent(): void
    {
        $deps = $this->makeDeps();
        $subject = [
            'id' => 1,
            'display_name' => 'A & B',
            'role' => UserRole::MEMBER,
            'status' => UserStatus::ACTIVE,
            'real_first_name' => 'Имя',
            'real_last_name' => '<script>',
            'voice_part' => 'tenor',
            'telegram_username' => 'tester',
            'telegram_id' => 42,
            'about_text' => '<b>ок</b>',
            'birth_day' => 0,
            'birth_month' => 0,
            'birth_year' => 0,
        ];

        $html = $deps->cards->buildHtml($subject, ['id' => 2], false);
        self::assertStringContainsString('A &amp; B', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('@tester', $html);
        self::assertStringContainsString('<b>ок</b>', $html);
        self::assertStringContainsString('Тенор', $html);
    }

    public function testProfileCardShowsPartAndHidesBirthYearForOtherViewer(): void
    {
        $deps = $this->makeDeps();
        $subject = [
            'id' => 1,
            'display_name' => 'Участник',
            'role' => UserRole::MEMBER,
            'status' => UserStatus::ACTIVE,
            'real_first_name' => 'Имя',
            'real_last_name' => 'Фамилия',
            'voice_part' => 'tenor',
            'telegram_username' => null,
            'telegram_id' => 55,
            'about_text' => '',
            'birth_day' => 12,
            'birth_month' => 3,
            'birth_year' => 1995,
        ];

        $html = $deps->cards->buildHtml($subject, ['id' => 2], false);
        self::assertStringNotContainsString('1995', $html);
        self::assertStringContainsString('12', $html);
        self::assertStringContainsString('tg://user?id=55', $html);

        $own = $deps->cards->buildHtml($subject, ['id' => 1], false);
        self::assertStringContainsString('1995', $own);
    }

    public function testIntroPicksUnseenBeforeRepeats(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $seen = new UserIntroSeenRepository($pdo);
        $state = new UserIntroViewerStateRepository($pdo);

        $viewerId = $users->create(10_001, 'Я', 'soprano_1', UserRole::MEMBER, UserStatus::ACTIVE);
        $aId = $users->create(10_002, 'А', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $bId = $users->create(10_003, 'Б', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->updateRealName($aId, 'Анна', 'А');
        $users->updateRealName($bId, 'Борис', 'Б');

        $order = 0;
        $intro = new IntroDayService(
            $users,
            $seen,
            $state,
            static function (int $max) use (&$order): int {
                return $order++ <= 0 ? 0 : $max;
            },
        );

        $first = $intro->pickNext($viewerId);
        self::assertSame('ok', $first['status']);
        $firstId = (int) $first['subject']['id'];

        $second = $intro->pickNext($viewerId);
        $secondId = (int) $second['subject']['id'];
        self::assertNotSame($firstId, $secondId);

        $third = $intro->pickNext($viewerId);
        self::assertSame('ok', $third['status']);
        self::assertTrue($third['show_all_complete_banner'] ?? false);
        self::assertNotSame($secondId, (int) $third['subject']['id']);
    }

    public function testIntroNewMemberIsUnseenFirst(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $seen = new UserIntroSeenRepository($pdo);
        $state = new UserIntroViewerStateRepository($pdo);

        $viewerId = $users->create(11_001, 'Я', 'soprano_1', UserRole::MEMBER, UserStatus::ACTIVE);
        $aId = $users->create(11_002, 'А', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->updateRealName($aId, 'Анна', null);
        $seen->markSeen($viewerId, $aId);

        $newId = $users->create(11_003, 'Н', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->updateRealName($newId, 'Новый', null);

        $intro = new IntroDayService($users, $seen, $state, static fn (int $max): int => $max);
        $pick = $intro->pickNext($viewerId);
        self::assertSame($newId, (int) ($pick['subject']['id'] ?? 0));
    }

    public function testIntroEmptyWhenNobodyElseFilledProfile(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $viewerId = $users->create(12_001, 'Один', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->updateRealName($viewerId, 'Один', null);

        $intro = new IntroDayService(
            $users,
            new UserIntroSeenRepository($pdo),
            new UserIntroViewerStateRepository($pdo),
        );
        self::assertSame('empty', $intro->pickNext($viewerId)['status']);
    }

    public function testAlphabeticalListSortsYoAfterE(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $lists = new ParticipantListService($users, $texts);

        $idE = $users->create(20_001, 'x', 'soprano_1', UserRole::MEMBER, UserStatus::ACTIVE);
        $idYo = $users->create(20_002, 'y', 'soprano_1', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->updateRealName($idE, 'Имя', 'Елов');
        $users->updateRealName($idYo, 'Имя', 'Ёлкин');

        $lines = $lists->buildAlphabeticalLines();
        self::assertCount(2, array_filter($lines, static fn (string $l): bool => preg_match('/^\d+\./', $l) === 1));
        self::assertStringContainsString('Елов', $lines[0]);
        self::assertStringContainsString('Ёлкин', $lines[1]);
    }

    public function testListsExcludeConductorAndGroupByVoicePartOrder(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $lists = new ParticipantListService($users, $texts);

        $users->upsertConductor(30_001, 'Дирижёр');
        $users->updateRealName(
            $users->create(30_002, 'm', VoicePart::CODES[0], UserRole::MEMBER, UserStatus::ACTIVE),
            'Соп',
            'Один',
        );
        $users->updateRealName(
            $users->create(30_003, 'm', VoicePart::CODES[count(VoicePart::CODES) - 1], UserRole::MEMBER, UserStatus::ACTIVE),
            'Бас',
            'Один',
        );

        $text = implode("\n", $lists->buildByVoicePartsLines());
        self::assertStringNotContainsString('Дирижёр', $text);
        self::assertTrue(strpos($text, $texts->get('parts.' . VoicePart::CODES[0])) < strpos(
            $text,
            $texts->get('parts.' . VoicePart::CODES[count(VoicePart::CODES) - 1]),
        ));
    }

    public function testSelectedPartsListOnlyIncludesChosenBlocks(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $lists = new ParticipantListService($users, $texts);

        $users->updateRealName(
            $users->create(40_001, 'm', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE),
            'Тенор',
            'Тест',
        );
        $users->updateRealName(
            $users->create(40_002, 'm', 'bass', UserRole::MEMBER, UserStatus::ACTIVE),
            'Бас',
            'Тест',
        );

        $lines = $lists->buildSelectedPartsLines(['tenor']);
        $joined = implode("\n", $lines);
        self::assertStringContainsString($texts->get('parts.tenor'), $joined);
        self::assertStringNotContainsString($texts->get('parts.bass'), $joined);
    }

    public function testParticipantListsAccessOnlyForStaffRoles(): void
    {
        $access = new AccessControl($this->testConfig());
        self::assertFalse($access->canViewParticipantLists([
            'role' => UserRole::MEMBER,
            'status' => UserStatus::ACTIVE,
        ]));
        self::assertTrue($access->canViewParticipantLists([
            'role' => UserRole::ADMIN,
            'status' => UserStatus::ACTIVE,
        ]));
        self::assertTrue($access->canViewParticipantLists([
            'role' => UserRole::CONDUCTOR,
            'status' => UserStatus::ACTIVE,
        ]));
    }

    public function testMissingRealNameSuffixInAlphabeticalList(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $lists = new ParticipantListService($users, $texts);

        $users->create(50_001, 'Только ник', 'alto_1', UserRole::MEMBER, UserStatus::ACTIVE);

        $lines = $lists->buildAlphabeticalLines();
        $joined = implode("\n", $lines);
        self::assertStringContainsString($texts->get('participant_lists.missing_real_name_suffix'), $joined);
        self::assertStringContainsString($texts->get('participant_lists.missing_real_name_footer', ['count' => '1']), $joined);
    }

    private function makeDeps(): ProfileIntroDeps
    {
        $config = $this->testConfig();
        $pdo = Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $flows = new UserFlowRepository($pdo);
        $photos = new UserProfilePhotoRepository($pdo);
        $access = new AccessControl($config);
        $roles = new UserRolePresenter($texts);
        $birthdays = new ProfileBirthdayFormatter($texts);
        $cards = new ProfileCardService($texts, $roles, $birthdays, $photos);
        $seen = new UserIntroSeenRepository($pdo);
        $viewerState = new UserIntroViewerStateRepository($pdo);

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
        );
    }

    private function testConfig(): Config
    {
        return new Config(
            botToken: 'test-token',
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
            webhookSecret: 'secret',
            adminPagesKey: 'admin-key',
            webhookUrl: '',
            fakeNow: null,
        );
    }
}