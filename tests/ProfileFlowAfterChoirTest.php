<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Handlers\ChoirSectionHandler;
use App\Handlers\ChoirSectionDeps;
use App\Handlers\ProfileExtendedHandler;
use App\Handlers\ProfileIntroDeps;
use App\Handlers\SongMemberHandler;
use App\Repositories\ChoirFactRepository;
use App\Repositories\ChoirFactSeenRepository;
use App\Repositories\ChoirInfoRepository;
use App\Repositories\JobDeliveryRepository;
use App\Repositories\MaterialRepository;
use App\Repositories\SongRepository;
use App\Repositories\UserActionRepository;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserIntroSeenRepository;
use App\Repositories\UserIntroViewerStateRepository;
use App\Repositories\UserOpenMenuRepository;
use App\Repositories\UserProfilePhotoRepository;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Services\ChoirFactPickerService;
use App\Services\ChoirMemberSearchService;
use App\Services\IntroDayService;
use App\Services\ParticipantListService;
use App\Services\ProfileBirthdayFormatter;
use App\Services\ProfileCardService;
use App\Services\ProfileSummaryPresenter;
use App\Services\UserRolePresenter;
use App\Services\VoicePartMultiKeyboard;
use App\Telegram\InteractiveMenuService;
use App\Text\TextRepository;
use App\Tests\Support\MaterialsTestDeps;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;

final class ProfileFlowAfterChoirTest extends TestCase
{
    private const MEMBER_TG = 88_001;

    private const ADMIN_TG = 88_002;

    public function testMemberRealNameSurvivesChoirFlowChain(): void
    {
        ['profile' => $profile, 'choir' => $choir] = $this->bundle();
        $tg = self::MEMBER_TG;
        $profile->users->create($tg, 'Участник', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $profile->flows->set($tg, ProfileExtendedHandler::FLOW_REAL_NAME, []);

        $bot = Nutgram::fake();
        $text = 'Дарина Джанзакова';
        self::assertFalse(ChoirSectionHandler::handleFlowMessage($bot, $choir, $tg, $text));
        self::assertTrue(ProfileExtendedHandler::handleFlowMessage($bot, $profile, $tg, $text));

        $user = $profile->users->findByTelegramId($tg);
        self::assertNotNull($user);
        self::assertSame('Дарина', $user['real_first_name']);
        self::assertSame('Джанзакова', $user['real_last_name']);
        self::assertNull($profile->flows->get($tg));
    }

    public function testMemberBirthdayFlowAfterChoirHandler(): void
    {
        ['profile' => $profile, 'choir' => $choir] = $this->bundle();
        $tg = self::MEMBER_TG;
        $uid = $profile->users->create($tg, 'Участник', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $profile->flows->set($tg, ProfileExtendedHandler::FLOW_BIRTHDAY, []);

        $bot = Nutgram::fake();
        $text = '12.03.1995';
        self::assertFalse(ChoirSectionHandler::handleFlowMessage($bot, $choir, $tg, $text));
        self::assertTrue(ProfileExtendedHandler::handleFlowMessage($bot, $profile, $tg, $text));

        $user = $profile->users->findById($uid);
        self::assertNotNull($user);
        self::assertSame(12, (int) $user['birth_day']);
        self::assertSame(3, (int) $user['birth_month']);
        self::assertSame(1995, (int) $user['birth_year']);
    }

    public function testMemberAboutFlowAfterChoirHandler(): void
    {
        ['profile' => $profile, 'choir' => $choir] = $this->bundle();
        $tg = self::MEMBER_TG;
        $uid = $profile->users->create($tg, 'Участник', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $profile->flows->set($tg, ProfileExtendedHandler::FLOW_ABOUT, ['mode' => 'fresh']);

        $bot = Nutgram::fake();
        $text = 'Пою в хоре';
        self::assertFalse(ChoirSectionHandler::handleFlowMessage($bot, $choir, $tg, $text));
        self::assertTrue(ProfileExtendedHandler::handleFlowMessage($bot, $profile, $tg, $text));

        $user = $profile->users->findById($uid);
        self::assertNotNull($user);
        self::assertSame('Пою в хоре', $user['about_text']);
    }

    public function testAdminProfileCancelDoesNotOpenChoirManage(): void
    {
        ['profile' => $profile, 'choir' => $choir] = $this->bundle();
        $tg = self::ADMIN_TG;
        $profile->users->create($tg, 'Админ', 'tenor', UserRole::ADMIN, UserStatus::ACTIVE);
        $profile->flows->set($tg, ProfileExtendedHandler::FLOW_REAL_NAME, []);

        $bot = Nutgram::fake();
        $cancel = $profile->texts->get('buttons.cancel');
        self::assertFalse(ChoirSectionHandler::handleFlowMessage($bot, $choir, $tg, $cancel));
        self::assertSame(
            ProfileExtendedHandler::FLOW_REAL_NAME,
            $profile->flows->get($tg)['flow'] ?? null,
        );
    }

    public function testMemberSongSearchNotClearedByChoirHandler(): void
    {
        $config = $this->testConfig();
        $pdo = Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $flows = new UserFlowRepository($pdo);
        $users->create(self::MEMBER_TG, 'Участник', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);

        $songs = new SongRepository($pdo);
        $songs->create('Уникальная песня тест');

        $materials = MaterialsTestDeps::build(
            $config,
            $pdo,
            $users,
            $flows,
            $songs,
            new MaterialRepository($pdo),
            $texts,
            new InteractiveMenuService(new UserOpenMenuRepository($pdo)),
        );
        ['choir' => $choir] = $this->bundleFromParts($config, $pdo, $users, $flows, $texts);

        $tg = self::MEMBER_TG;
        $flows->set($tg, 'song_search', []);
        $bot = Nutgram::fake();

        self::assertFalse(ChoirSectionHandler::handleFlowMessage($bot, $choir, $tg, 'Уникальная'));
        self::assertTrue(SongMemberHandler::handleFlowMessage(
            $bot,
            $materials,
            $materials->delivery,
            $tg,
            'Уникальная',
        ));
        self::assertNull($flows->get($tg));
    }

    /**
     * @return array{profile: ProfileIntroDeps, choir: ChoirSectionDeps}
     */
    private function bundle(): array
    {
        $config = $this->testConfig();
        $pdo = Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $flows = new UserFlowRepository($pdo);

        return $this->bundleFromParts($config, $pdo, $users, $flows, $texts);
    }

    /**
     * @return array{profile: ProfileIntroDeps, choir: ChoirSectionDeps}
     */
    private function bundleFromParts(
        Config $config,
        \PDO $pdo,
        UserRepository $users,
        UserFlowRepository $flows,
        TextRepository $texts,
    ): array {
        $photos = new UserProfilePhotoRepository($pdo);
        $access = new AccessControl($config);
        $roles = new UserRolePresenter($texts);
        $birthdays = new ProfileBirthdayFormatter($texts);
        $cards = new ProfileCardService($config, $texts, $roles, $birthdays, $photos);
        $seen = new UserIntroSeenRepository($pdo);
        $viewerState = new UserIntroViewerStateRepository($pdo);
        $summary = new ProfileSummaryPresenter($texts, $users, $birthdays, $photos);

        $profile = new ProfileIntroDeps(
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

        $choir = new ChoirSectionDeps(
            $profile,
            new ChoirInfoRepository($pdo),
            new ChoirFactRepository($pdo),
            new ChoirFactSeenRepository($pdo),
            new ChoirMemberSearchService($users, $texts),
            new ChoirFactPickerService(new ChoirFactRepository($pdo), new ChoirFactSeenRepository($pdo)),
            new UserActionRepository($pdo),
        );

        return ['profile' => $profile, 'choir' => $choir];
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