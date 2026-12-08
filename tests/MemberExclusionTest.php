<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\AttendanceMark;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Repositories\AttendanceMarkRepository;
use App\Repositories\BlockEventRepository;
use App\Repositories\BroadcastRepository;
use App\Repositories\MemberEventRepository;
use App\Repositories\MaterialRepository;
use App\Repositories\ProgramRepository;
use App\Repositories\RegistrationRepository;
use App\Repositories\RehearsalRepository;
use App\Repositories\UserActionRepository;
use App\Repositories\UserProfilePhotoRepository;
use App\Repositories\UserRepository;
use App\Services\MemberExclusionService;
use App\Services\ParticipantListService;
use App\Text\TextRepository;
use PHPUnit\Framework\TestCase;

final class MemberExclusionTest extends TestCase
{
    public function testMigrationAddsExcludedStatusAndMemberEvents(): void
    {
        $pdo = $this->pdo();
        $stmt = $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'users'");
        $sql = (string) $stmt->fetchColumn();
        self::assertStringContainsString('excluded', $sql);

        $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'member_events'");
        self::assertNotFalse($stmt->fetchColumn());
    }

    public function testExcludedNotInActiveListsOrBroadcastRecipients(): void
    {
        $config = $this->config();
        $pdo = $this->pdo();
        $users = new UserRepository($pdo);
        $users->upsertOwner(1, 'Админ');
        $users->create(10, 'Исключённый', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $excluded = $users->findByTelegramId(10);
        self::assertNotNull($excluded);

        $service = $this->exclusionService($pdo, $users);
        $admin = $users->findByTelegramId(1);
        self::assertNotNull($admin);
        $service->exclude((int) $admin['id'], (int) $excluded['id']);

        $excluded = $users->findByTelegramId(10);
        self::assertSame(UserStatus::EXCLUDED, $excluded['status'] ?? '');

        $rosterIds = array_map(
            static fn (array $row): int => (int) $row['telegram_id'],
            $users->listActiveChoirRoster(),
        );
        self::assertNotContains(10, $rosterIds);
        self::assertNotContains(10, $users->listAllActiveTelegramIds());

        $participantIds = array_map(
            static fn (array $row): int => (int) $row['telegram_id'],
            $users->listActiveParticipants(),
        );
        self::assertNotContains(10, $participantIds);
    }

    public function testCannotExcludeSelfOrConductor(): void
    {
        $pdo = $this->pdo();
        $users = new UserRepository($pdo);
        $users->upsertOwner(1, 'Владелец');
        $users->create(20, 'Участник', 'alto_1', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->create(30, 'Дирижёр', 'soprano_1', UserRole::CONDUCTOR, UserStatus::ACTIVE);
        $service = $this->exclusionService($pdo, $users);

        $owner = $users->findByTelegramId(1);
        $member = $users->findByTelegramId(20);
        $conductor = $users->findByTelegramId(30);
        self::assertNotNull($owner);
        self::assertNotNull($member);
        self::assertNotNull($conductor);

        self::assertFalse($service->canExclude($owner, $owner));
        self::assertFalse($service->canExclude($conductor, $owner));

        $this->expectException(\InvalidArgumentException::class);
        $service->exclude((int) $owner['id'], (int) $owner['id']);
    }

    public function testRestoreAndReapplyViaRegistration(): void
    {
        $pdo = $this->pdo();
        $users = new UserRepository($pdo);
        $registrations = new RegistrationRepository($pdo);
        $users->upsertOwner(1, 'Админ');
        $users->create(40, 'Вернувшийся', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);
        $member = $users->findByTelegramId(40);
        $admin = $users->findByTelegramId(1);
        self::assertNotNull($member);
        self::assertNotNull($admin);

        $service = $this->exclusionService($pdo, $users);
        $service->exclude((int) $admin['id'], (int) $member['id']);

        $marks = new AttendanceMarkRepository($pdo);
        $rehearsals = new RehearsalRepository($pdo);
        $rehearsalId = $rehearsals->create(
            null,
            '2026-01-10 18:00:00',
            '2026-01-10 20:00:00',
            'ул. Тест',
        );
        $marks->upsert($rehearsalId, (int) $member['id'], AttendanceMark::ATTENDED, 'manual');

        $service->restore((int) $admin['id'], (int) $member['id']);
        $restored = $users->findById((int) $member['id']);
        self::assertSame(UserStatus::ACTIVE, $restored['status'] ?? '');
        self::assertNull($restored['excluded_at'] ?? null);

        $service->exclude((int) $admin['id'], (int) $member['id']);
        $requestId = $registrations->create((int) $member['id']);
        $users->activateAfterRegistration((int) $member['id']);
        $again = $users->findById((int) $member['id']);
        self::assertSame(UserStatus::ACTIVE, $again['status'] ?? '');
        self::assertNull($again['excluded_at'] ?? null);

        $registrations->resolve($requestId, 'accepted');
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM attendance_marks WHERE user_id = ?');
        $stmt->execute([(int) $member['id']]);
        self::assertSame(1, (int) $stmt->fetchColumn());
    }

    public function testPurgeReassignsAuthorContentAndDeletesUser(): void
    {
        $pdo = $this->pdo();
        $users = new UserRepository($pdo);
        $broadcasts = new BroadcastRepository($pdo);
        $programs = new ProgramRepository($pdo);
        $materials = new MaterialRepository($pdo);
        $users->upsertOwner(1, 'Админ');
        $users->create(50, 'К удалению', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $member = $users->findByTelegramId(50);
        $admin = $users->findByTelegramId(1);
        self::assertNotNull($member);
        self::assertNotNull($admin);

        $service = $this->exclusionService($pdo, $users);
        $service->exclude((int) $admin['id'], (int) $member['id']);

        $broadcastId = $broadcasts->createText((int) $member['id'], 'Тест рассылки');
        $programId = $programs->create('Концерт', (int) $member['id'], null);

        $service->purgeExcluded((int) $admin['id'], (int) $member['id']);

        self::assertNull($users->findById((int) $member['id']));
        $broadcast = $broadcasts->find($broadcastId);
        self::assertNotNull($broadcast);
        self::assertSame((int) $admin['id'], (int) $broadcast['author_user_id']);
        $program = $programs->find($programId);
        self::assertNotNull($program);
        self::assertSame((int) $admin['id'], (int) $program['created_by']);

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM attendance_marks WHERE user_id = ?');
        $stmt->execute([(int) $member['id']]);
        self::assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testPurgeForbiddenForActiveMember(): void
    {
        $pdo = $this->pdo();
        $users = new UserRepository($pdo);
        $users->upsertOwner(1, 'Админ');
        $users->create(60, 'Активный', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $member = $users->findByTelegramId(60);
        $admin = $users->findByTelegramId(1);
        self::assertNotNull($member);
        self::assertNotNull($admin);

        $service = $this->exclusionService($pdo, $users);
        self::assertFalse($service->canPurge($member, $admin));
    }

    public function testIntroAndParticipantListsSkipExcluded(): void
    {
        $pdo = $this->pdo();
        $users = new UserRepository($pdo);
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users->create(70, 'В списке', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->create(71, 'Вне списка', 'alto_1', UserRole::MEMBER, UserStatus::EXCLUDED);
        $viewer = $users->findByTelegramId(70);
        self::assertNotNull($viewer);

        $candidates = $users->listIntroCandidates((int) $viewer['id']);
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $candidates);
        self::assertNotContains((int) ($users->findByTelegramId(71)['id'] ?? 0), $ids);

        $lists = new ParticipantListService($users, $texts);
        $joined = implode("\n", $lists->buildAlphabeticalLines());
        self::assertStringNotContainsString('Вне списка', $joined);
    }

    private function exclusionService(\PDO $pdo, UserRepository $users): MemberExclusionService
    {
        return new MemberExclusionService(
            $users,
            new MemberEventRepository($pdo),
            new BroadcastRepository($pdo),
            new ProgramRepository($pdo),
            new MaterialRepository($pdo),
            new UserProfilePhotoRepository($pdo),
        );
    }

    private function config(): Config
    {
        return new Config(
            botToken: 'test-token',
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
            webhookSecret: 'secret',
            adminPagesKey: 'admin-key',
            webhookUrl: '',
            fakeNow: null,
        );
    }

    private function pdo(): \PDO
    {
        $pdo = Connection::make($this->config());
        (new Migrator($pdo, 'sqlite'))->migrate();

        return $pdo;
    }
}