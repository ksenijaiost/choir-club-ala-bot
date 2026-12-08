<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Repositories\ChoirFactRepository;
use App\Repositories\ChoirFactSeenRepository;
use App\Repositories\UserProfilePhotoRepository;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Services\ChoirFactPickerService;
use App\Services\ChoirMemberSearchService;
use App\Services\ProfileBirthdayFormatter;
use App\Services\ProfileCardService;
use App\Services\UserRolePresenter;
use App\Telegram\MenuKeyboard;
use App\Text\TextRepository;
use PHPUnit\Framework\TestCase;

final class ChoirSectionTest extends TestCase
{
    public function testMenuShowsOurChoirInsteadOfDailyIntro(): void
    {
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $labels = MenuKeyboard::buttonLabelsForUser($texts, [
            'role' => UserRole::MEMBER,
            'status' => UserStatus::ACTIVE,
        ]);

        self::assertContains($texts->get('menu.our_choir'), $labels);
        self::assertNotContains($texts->get('menu.daily_intro'), $labels);
    }

    public function testMigration033TablesExist(): void
    {
        $pdo = $this->pdo();
        foreach (['choir_info', 'choir_facts', 'choir_fact_seen'] as $table) {
            self::assertNotFalse($pdo->query('SELECT 1 FROM ' . $table . ' LIMIT 0'));
        }
    }

    public function testConductorInIntroCandidates(): void
    {
        $pdo = $this->pdo();
        $users = new UserRepository($pdo);
        $users->create(10, 'Участник', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->updateAboutText((int) ($users->findByTelegramId(10)['id'] ?? 0), 'Привет');
        $users->create(20, 'Дирижёр', 'soprano_1', UserRole::CONDUCTOR, UserStatus::ACTIVE);
        $users->updateAboutText((int) ($users->findByTelegramId(20)['id'] ?? 0), 'Я дирижёр');

        $member = $users->findByTelegramId(10);
        self::assertNotNull($member);
        $candidates = $users->listIntroCandidates((int) $member['id']);
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $candidates);
        self::assertContains((int) ($users->findByTelegramId(20)['id'] ?? 0), $ids);
    }

    public function testNameSearchYoAndCase(): void
    {
        $pdo = $this->pdo();
        $users = new UserRepository($pdo);
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $search = new ChoirMemberSearchService($users, $texts);
        $users->create(30, 'Алёна', 'alto_1', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->create(31, 'Алена Другая', 'soprano_1', UserRole::MEMBER, UserStatus::ACTIVE);

        $r1 = $search->searchByName('алена');
        self::assertSame('ok', $r1['status']);
        self::assertGreaterThanOrEqual(2, count($r1['users'] ?? []));

        $users->create(32, 'Иван', 'tenor', UserRole::MEMBER, UserStatus::BLOCKED);
        $r2 = $search->searchByName('иван');
        self::assertSame('none', $r2['status']);
    }

    public function testUsernameSearchWithAt(): void
    {
        $pdo = $this->pdo();
        $users = new UserRepository($pdo);
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $search = new ChoirMemberSearchService($users, $texts);
        $users->create(40, 'Ник', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);
        $row = $users->findByTelegramId(40);
        self::assertNotNull($row);
        $users->updateTelegramUsername((int) $row['id'], 'ChoirNick');

        $ok = $search->searchByUsername('@choirnick');
        self::assertSame('ok', $ok['status']);
        self::assertCount(1, $ok['users'] ?? []);
    }

    public function testFactPickerCyclesUnseenFirst(): void
    {
        $pdo = $this->pdo();
        $facts = new ChoirFactRepository($pdo);
        $seen = new ChoirFactSeenRepository($pdo);
        $users = new UserRepository($pdo);
        $users->create(100, 'Смотритель', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $viewer = $users->findByTelegramId(100);
        self::assertNotNull($viewer);
        $viewerId = (int) $viewer['id'];

        $id1 = $facts->create('Факт 1', null);
        $id2 = $facts->create('Факт 2', null);
        $picker = new ChoirFactPickerService($facts, $seen, static fn (int $max): int => 0);

        $pick1 = $picker->pickNext($viewerId);
        self::assertSame('ok', $pick1['status']);
        self::assertSame($id1, (int) ($pick1['fact']['id'] ?? 0));

        $pick2 = $picker->pickNext($viewerId);
        self::assertSame($id2, (int) ($pick2['fact']['id'] ?? 0));

        $pick3 = $picker->pickNext($viewerId);
        self::assertSame('ok', $pick3['status']);
    }

    public function testCanManageChoirInfoMatchesMaterialsUpload(): void
    {
        $access = new AccessControl($this->config());
        $admin = ['role' => UserRole::ADMIN, 'status' => UserStatus::ACTIVE];
        $member = ['role' => UserRole::MEMBER, 'status' => UserStatus::ACTIVE];
        self::assertTrue($access->canManageChoirInfo($admin));
        self::assertFalse($access->canManageChoirInfo($member));
    }

    public function testProfileCardHidesBirthYearForAdminViewer(): void
    {
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $cards = new ProfileCardService(
            $this->config(),
            $texts,
            new UserRolePresenter($texts),
            new ProfileBirthdayFormatter($texts),
            new UserProfilePhotoRepository($this->pdo()),
        );

        $subject = [
            'id' => 1,
            'display_name' => 'Тест',
            'role' => UserRole::MEMBER,
            'voice_part' => 'tenor',
            'birth_day' => 5,
            'birth_month' => 3,
            'birth_year' => 1990,
        ];
        $adminViewer = ['id' => 2, 'role' => UserRole::ADMIN];

        $public = $cards->buildHeaderHtml($subject, $adminViewer, false, true);
        self::assertStringNotContainsString('1990', $public);

        $adminView = $cards->buildHeaderHtml($subject, $adminViewer, true, true);
        self::assertStringContainsString('1990', $adminView);
    }

    private function pdo(): \PDO
    {
        $pdo = Connection::make($this->config());
        (new Migrator($pdo, 'sqlite'))->migrate();

        return $pdo;
    }

    private function config(): Config
    {
        return new Config(
            botToken: 'test',
            ownerTelegramId: '1',
            conductorTelegramId: '',
            adminChatId: '',
            dbConnection: 'sqlite',
            dbHost: '',
            dbPort: '',
            dbUsername: '',
            dbPassword: '',
            dbDatabase: ':memory:',
            timezone: 'Asia/Almaty',
            webhookSecret: 's',
            adminPagesKey: 'k',
            webhookUrl: '',
            fakeNow: null,
        );
    }
}