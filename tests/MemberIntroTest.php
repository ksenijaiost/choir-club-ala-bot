<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Domain\VoicePart;
use App\Handlers\IntroDayHandler;
use App\Handlers\ProfileExtendedHandler;
use App\Handlers\ProfileIntroDeps;
use App\Repositories\JobDeliveryRepository;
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
use App\Services\ProfileSummaryPresenter;
use App\Support\AttendanceFlowHelper;
use App\Telegram\TelegramHtml;
use App\Services\UserRolePresenter;
use App\Services\VoicePartMultiKeyboard;
use App\Telegram\InteractiveMenuService;
use App\Text\TextRepository;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Testing\FakeNutgram;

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

    public function testMigration030FilesExist(): void
    {
        $root = dirname(__DIR__) . '/migrations';
        self::assertFileExists($root . '/mysql/030_utf8mb4.sql');
        self::assertFileExists($root . '/sqlite/030_utf8mb4.sql');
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
        self::assertSame('all_complete', $third['status']);
        self::assertArrayNotHasKey('subject', $third);

        $fourth = $intro->pickNext($viewerId);
        self::assertSame('ok', $fourth['status']);
        self::assertArrayHasKey('subject', $fourth);
        self::assertNotSame($secondId, (int) $fourth['subject']['id']);
    }

    public function testIntroAllCompleteThenRandomAfterNewProfile(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $seen = new UserIntroSeenRepository($pdo);
        $state = new UserIntroViewerStateRepository($pdo);

        $viewerId = $users->create(10_010, 'Я', 'soprano_1', UserRole::MEMBER, UserStatus::ACTIVE);
        $aId = $users->create(10_011, 'А', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $bId = $users->create(10_012, 'Б', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->updateRealName($aId, 'Анна', 'А');
        $users->updateRealName($bId, 'Борис', 'Б');

        $intro = new IntroDayService($users, $seen, $state, static fn (int $max): int => 0);
        self::assertSame('ok', $intro->pickNext($viewerId)['status']);
        self::assertSame('ok', $intro->pickNext($viewerId)['status']);
        self::assertSame('all_complete', $intro->pickNext($viewerId)['status']);
        self::assertSame('ok', $intro->pickNext($viewerId)['status']);

        $newId = $users->create(10_013, 'Н', 'alto_1', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->updateRealName($newId, 'Новый', null);
        $pickNew = $intro->pickNext($viewerId);
        self::assertSame('ok', $pickNew['status']);
        self::assertSame($newId, (int) ($pickNew['subject']['id'] ?? 0));

        self::assertSame('all_complete', $intro->pickNext($viewerId)['status']);
    }

    public function testIntroDeliverAllCompleteShowsBannerAndButtons(): void
    {
        $deps = $this->makeDeps();
        $texts = $deps->texts;
        $tg = 55_001;
        $viewerId = $deps->users->create($tg, 'Я', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $aId = $deps->users->create(55_002, 'А', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);
        $bId = $deps->users->create(55_003, 'Б', 'alto_1', UserRole::MEMBER, UserStatus::ACTIVE);
        $deps->users->updateRealName($aId, 'Анна', null);
        $deps->users->updateRealName($bId, 'Борис', null);
        $deps->introDay->pickNext($viewerId);
        $deps->introDay->pickNext($viewerId);

        $viewer = $deps->users->findByTelegramId($tg);
        self::assertNotNull($viewer);

        $bot = Nutgram::fake();
        IntroDayHandler::deliver($bot, $deps, $viewer, 'chr:h', $texts->get('choir.back_to_hub'));

        $last = $this->lastOutgoingTextMessage($bot);
        self::assertNotNull($last);
        self::assertSame($texts->get('intro.all_complete_banner'), $last['text'] ?? '');
        $callbacks = $this->inlineCallbackData($last['reply_markup'] ?? null);
        self::assertContains('int:more', $callbacks);
        self::assertContains('chr:h', $callbacks);
    }

    public function testIntroMoreAfterAllCompleteDeliversRandomCard(): void
    {
        $deps = $this->makeDeps();
        $tg = 56_001;
        $viewerId = $deps->users->create($tg, 'Я', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $aId = $deps->users->create(56_002, 'А', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);
        $bId = $deps->users->create(56_003, 'Б', 'alto_1', UserRole::MEMBER, UserStatus::ACTIVE);
        $deps->users->updateRealName($aId, 'Анна', null);
        $deps->users->updateRealName($bId, 'Борис', null);

        $deps->introDay->pickNext($viewerId);
        $deps->introDay->pickNext($viewerId);
        self::assertSame('all_complete', $deps->introDay->pickNext($viewerId)['status']);

        $viewer = $deps->users->findByTelegramId($tg);
        self::assertNotNull($viewer);

        $bot = Nutgram::fake();
        IntroDayHandler::handleCallback($bot, $deps, 'int:more', $tg);

        $last = $this->lastOutgoingTextMessage($bot);
        self::assertNotNull($last);
        $text = (string) ($last['text'] ?? '');
        self::assertNotSame($deps->texts->get('intro.all_complete_banner'), $text);
        self::assertTrue(
            str_contains($text, 'Анна') || str_contains($text, 'Борис'),
            'Expected intro profile card for a known candidate',
        );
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

    public function testParticipantListMissingFiCountsOnlySelectedParts(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $lists = new ParticipantListService($users, $texts);

        $users->updateRealName(
            $users->create(60_001, 't', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE),
            'Тенор',
            'Ок',
        );
        $users->create(60_002, 'без фи', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);

        $lines = $lists->buildSelectedPartsLines(['tenor']);
        $joined = implode("\n", $lines);
        self::assertStringNotContainsString(
            $texts->get('participant_lists.missing_real_name_footer', ['count' => '1']),
            $joined,
        );
    }

    public function testStripPremiumEmojiFromStoredHtml(): void
    {
        $html = '<tg-emoji emoji-id="1">🙂</tg-emoji> и <b>жирный</b>';
        $clean = TelegramHtml::stripPremiumEmojiTags($html);
        self::assertStringNotContainsString('tg-emoji', $clean);
        self::assertStringContainsString('🙂', $clean);
        self::assertStringContainsString('<b>жирный</b>', $clean);
    }

    public function testAboutAppendAddsToExistingText(): void
    {
        $deps = $this->makeDeps();
        $uid = $deps->users->create(70_001, 'U', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $deps->users->updateAboutText($uid, 'первая строка');
        $deps->flows->set(70_001, ProfileExtendedHandler::FLOW_ABOUT, ['mode' => 'append']);

        $bot = Nutgram::fake();
        ProfileExtendedHandler::handleFlowMessage($bot, $deps, 70_001, 'вторая строка');

        $user = $deps->users->findById($uid);
        self::assertStringContainsString('первая строка', (string) ($user['about_text'] ?? ''));
        self::assertStringContainsString('вторая строка', (string) ($user['about_text'] ?? ''));
    }

    public function testAboutTooLongShowsCounts(): void
    {
        $deps = $this->makeDeps();
        $deps->users->create(70_002, 'U', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $deps->flows->set(70_002, ProfileExtendedHandler::FLOW_ABOUT, ['mode' => 'fresh']);
        $bot = Nutgram::fake();
        $long = str_repeat('а', TelegramHtml::ABOUT_MAX_VISIBLE_CHARS + 5);
        ProfileExtendedHandler::handleFlowMessage($bot, $deps, 70_002, $long);

        $history = $bot->getRequestHistory();
        $lastBody = (string) end($history)['request']->getBody();
        self::assertStringContainsString('4005', $lastBody);
        self::assertStringContainsString('4000', $lastBody);
    }

    public function testProfileCardLongAboutHintInCaption(): void
    {
        $deps = $this->makeDeps();
        $texts = $deps->texts;
        $subject = [
            'id' => 1,
            'display_name' => 'Участник',
            'role' => UserRole::MEMBER,
            'status' => UserStatus::ACTIVE,
            'real_first_name' => 'Имя',
            'real_last_name' => 'Фамилия',
            'voice_part' => 'tenor',
            'telegram_username' => 'u',
            'telegram_id' => 1,
            'about_text' => '<b>' . str_repeat('слово ', 400) . '</b>',
            'birth_day' => 0,
            'birth_month' => 0,
            'birth_year' => 0,
        ];
        $header = $deps->cards->buildHeaderHtml($subject, null, false);
        $full = $deps->cards->buildHtml($subject, null, false);
        self::assertGreaterThan(1024, TelegramHtml::visibleLength($full));
        self::assertLessThanOrEqual(1024, TelegramHtml::visibleLength($header . "\n\n" . $texts->get('profile.card_about_below')));
    }

    public function testIntroSingleCandidateReturnsNoMoreAfterShown(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $seen = new UserIntroSeenRepository($pdo);
        $state = new UserIntroViewerStateRepository($pdo);
        $intro = new IntroDayService($users, $seen, $state);

        $viewerId = $users->create(80_001, 'Я', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $otherId = $users->create(80_002, 'О', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->updateRealName($otherId, 'Друг', null);

        self::assertSame('ok', $intro->pickNext($viewerId)['status']);
        self::assertSame('no_more', $intro->pickNext($viewerId)['status']);
    }

    public function testAttendanceClearPreservesProfilePhotoFlow(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $flows = new UserFlowRepository($pdo);
        $tg = 90_001;
        $flows->set($tg, ProfileExtendedHandler::FLOW_PHOTOS, []);
        AttendanceFlowHelper::clearIfAttendance($flows, $tg);
        self::assertSame(ProfileExtendedHandler::FLOW_PHOTOS, $flows->get($tg)['flow']);

        $flows->set($tg, 'absence_reason', ['rehearsal_id' => 1]);
        AttendanceFlowHelper::clearIfAttendance($flows, $tg);
        self::assertNull($flows->get($tg));
    }

    public function testKeyboardAnchorsAreVisibleText(): void
    {
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        self::assertStringNotContainsString('⠀', $texts->get('profile.preview_keyboard_anchor'));
        self::assertStringContainsString('👆', $texts->get('intro.card_keyboard_anchor'));
    }

    public function testPreviewHidesBirthYearEvenForAdminSubject(): void
    {
        $deps = $this->makeDeps();
        $subject = [
            'id' => 1,
            'display_name' => 'Админ',
            'role' => UserRole::ADMIN,
            'status' => UserStatus::ACTIVE,
            'real_first_name' => 'Имя',
            'real_last_name' => 'Фамилия',
            'voice_part' => 'tenor',
            'telegram_username' => null,
            'telegram_id' => 55,
            'about_text' => '',
            'birth_day' => 19,
            'birth_month' => 5,
            'birth_year' => 1995,
        ];

        $html = $deps->cards->buildHtml($subject, null, false);
        self::assertStringNotContainsString('1995', $html);

        $own = $deps->cards->buildHtml($subject, $subject, false);
        self::assertStringContainsString('1995', $own);
    }

    public function testProfileCardWithoutRealNameHasNoBlankNameLine(): void
    {
        $deps = $this->makeDeps();
        $subject = [
            'id' => 1,
            'display_name' => 'Только ник',
            'role' => UserRole::MEMBER,
            'status' => UserStatus::ACTIVE,
            'real_first_name' => '',
            'real_last_name' => '',
            'voice_part' => 'tenor',
            'telegram_username' => 'nick',
            'telegram_id' => 1,
            'about_text' => 'Привет',
            'birth_day' => 0,
            'birth_month' => 0,
            'birth_year' => 0,
        ];

        $lines = explode("\n", $deps->cards->buildHeaderHtml($subject, null, false));
        self::assertCount(3, $lines);
        self::assertStringContainsString('Только ник', $lines[0]);
    }

    public function testIntroCandidateWithOnlyBirthday(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $viewerId = $users->create(91_001, 'Я', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $candId = $users->create(91_002, 'ДР', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->updateBirthday($candId, 19, 5, null);

        $candidates = $users->listIntroCandidates($viewerId);
        self::assertCount(1, $candidates);
        self::assertSame($candId, (int) $candidates[0]['id']);
    }

    public function testIntroCandidateWithOnlyAbout(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $viewerId = $users->create(92_001, 'Я', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $candId = $users->create(92_002, 'О', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->updateAboutText($candId, 'текст');

        self::assertCount(1, $users->listIntroCandidates($viewerId));
    }

    public function testIntroCandidateWithOnlyPhoto(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $photos = new UserProfilePhotoRepository($pdo);
        $viewerId = $users->create(93_001, 'Я', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $candId = $users->create(93_002, 'Ф', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);
        $photos->addPhoto($candId, 'file');

        self::assertCount(1, $users->listIntroCandidates($viewerId));
    }

    public function testEmptyProfileNotIntroCandidate(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $viewerId = $users->create(94_001, 'Я', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->create(94_002, 'Пусто', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);

        self::assertSame([], $users->listIntroCandidates($viewerId));
    }

    public function testMyProfileSummaryPreview(): void
    {
        $deps = $this->makeDeps();
        $uid = $deps->users->create(95_001, 'Ник', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $deps->users->updateRealName($uid, 'Имя', 'Фамилия');
        $deps->users->updateAboutText($uid, '<b>' . str_repeat('абв ', 40) . '</b>');
        $user = $deps->users->findById($uid);
        $fields = $deps->summary->myProfileFieldLines($user, true);
        self::assertStringContainsString('Имя Фамилия', $fields['real_name']);
        self::assertStringEndsWith('…', $fields['about']);
        self::assertStringNotContainsString('<b>', $fields['about']);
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
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lastOutgoingTextMessage(Nutgram $bot): ?array
    {
        if (!$bot instanceof FakeNutgram) {
            return null;
        }

        foreach (array_reverse($bot->getRequestHistory()) as $transaction) {
            $request = $transaction['request'] ?? null;
            if (!$request instanceof \Psr\Http\Message\RequestInterface) {
                continue;
            }
            $path = (string) $request->getUri();
            if (!str_contains($path, 'sendMessage')) {
                continue;
            }
            $raw = (string) $request->getBody();
            if ($raw === '') {
                continue;
            }
            /** @var array<string, mixed>|null $decoded */
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function inlineCallbackData(mixed $replyMarkup): array
    {
        if (!is_array($replyMarkup)) {
            return [];
        }
        $rows = $replyMarkup['inline_keyboard'] ?? [];
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ($row as $button) {
                if (!is_array($button)) {
                    continue;
                }
                $cb = $button['callback_data'] ?? null;
                if (is_string($cb) && $cb !== '') {
                    $out[] = $cb;
                }
            }
        }

        return $out;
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