<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Handlers\ProfileExtendedHandler;
use App\Handlers\ProgramAdminNotesFilesSupport;
use App\Handlers\ProgramMemberHandler;
use App\Repositories\ProgramFileRepository;
use App\Repositories\ProgramRepository;
use App\Repositories\SongRepository;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Services\ProgramFileDeliveryService;
use App\Services\ProgramMessageBuilder;
use App\Tests\Support\AchievementServiceFactory;
use App\Tests\Support\ProgramTestDepsFactory;
use App\Tests\Support\RecordingTelegramOutbound;
use App\Text\TextRepository;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Testing\FakeNutgram;

final class ProgramNotesAndFilesTest extends TestCase
{
    public function testMigration035ColumnsAndTable(): void
    {
        $pdo = $this->pdo();
        $columns = [];
        foreach ($pdo->query('PRAGMA table_info(programs)') as $row) {
            $columns[] = (string) $row['name'];
        }
        self::assertContains('notes', $columns);
        $pdo->query('SELECT 1 FROM program_files LIMIT 0');
    }

    public function testNotesUpdateClearAndChangedFlag(): void
    {
        $pdo = $this->pdo();
        $users = new UserRepository($pdo);
        $creator = $users->create(71_001, 'Админ', 'tenor', UserRole::ADMIN, UserStatus::ACTIVE);
        $programs = new ProgramRepository($pdo);
        $id = $programs->create('Концерт', $creator, null);
        $programs->markNotified($id);

        $programs->updateNotes($id, "Строка 1\nСтрока 2 🎵");
        $row = $programs->find($id);
        self::assertNotNull($row);
        self::assertSame("Строка 1\nСтрока 2 🎵", $row['notes']);
        self::assertSame(1, (int) ($row['changed_since_notify'] ?? 0));

        $long = str_repeat('а', ProgramRepository::NOTES_MAX + 50);
        $programs->updateNotes($id, $long);
        $row = $programs->find($id);
        self::assertNotNull($row);
        self::assertSame(ProgramRepository::NOTES_MAX, mb_strlen((string) $row['notes']));

        $programs->updateNotes($id, null);
        $cleared = $programs->find($id);
        self::assertNotNull($cleared);
        self::assertNull($cleared['notes'] ?? null);
    }

    public function testFilesLimitOrderCaptionAndDelete(): void
    {
        $pdo = $this->pdo();
        $users = new UserRepository($pdo);
        $creator = $users->create(71_002, 'Админ', 'tenor', UserRole::ADMIN, UserStatus::ACTIVE);
        $programs = new ProgramRepository($pdo);
        $files = new ProgramFileRepository($pdo, $programs);
        $programId = $programs->create('С файлами', $creator, null);

        for ($i = 0; $i < 10; $i++) {
            $added = $files->addFile($programId, 'document', 'fid' . $i, 'doc' . $i . '.pdf', 'cap' . $i, $creator);
            self::assertIsInt($added);
        }
        self::assertFalse($files->addFile($programId, 'photo', 'extra', null, null, $creator));

        $list = $files->listForProgram($programId);
        self::assertCount(10, $list);
        self::assertSame('doc0.pdf', $list[0]['file_name']);
        self::assertSame('cap0', $list[0]['caption']);

        $firstId = (int) $list[0]['id'];
        self::assertTrue($files->deleteFile($firstId, $programId));
        self::assertSame(9, $files->countForProgram($programId));
        $listAfter = $files->listForProgram($programId);
        self::assertSame('doc1.pdf', $listAfter[0]['file_name']);
    }

    public function testMemberCardAndNotifyIncludeNotesAndFiles(): void
    {
        $pdo = $this->pdo();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $creator = $users->create(71_003, 'Админ', 'tenor', UserRole::ADMIN, UserStatus::ACTIVE);
        $programs = new ProgramRepository($pdo);
        $files = new ProgramFileRepository($pdo, $programs);
        $builder = new ProgramMessageBuilder($texts, $programs, $files);
        $programId = $programs->create('Концерт', $creator, null);
        $programs->updateNotes($programId, 'Дресс-код: чёрное');
        $files->addFile($programId, 'voice', 'v1', null, 'Голос', $creator);

        $program = $programs->find($programId);
        self::assertNotNull($program);
        $card = $builder->memberCardBody($program);
        self::assertStringContainsString('Дресс-код: чёрное', $card);

        $notify = $builder->notifyBody($program, false);
        self::assertStringContainsString('Дресс-код', $notify);
        self::assertStringContainsString('файлы (1)', $notify);
    }

    public function testMemberFilesCallbackSendsAttachments(): void
    {
        $config = $this->config();
        $pdo = $this->pdo();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $flows = new UserFlowRepository($pdo);
        $programs = new ProgramRepository($pdo);
        $songs = new SongRepository($pdo);
        $memberId = $users->create(71_004, 'Участник', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $creator = $users->create(71_005, 'Админ', 'bass', UserRole::ADMIN, UserStatus::ACTIVE);
        $files = ProgramTestDepsFactory::fileRepository($pdo, $programs);
        $programId = $programs->create('К', $creator, null);
        $files->addFile($programId, 'document', 'doc-fid', 'a.pdf', null, $creator);
        $files->addFile($programId, 'photo', 'photo-fid', null, 'pic', $creator);

        $programDeps = ProgramTestDepsFactory::deps(
            $config,
            $pdo,
            $texts,
            $users,
            $flows,
            $programs,
            $songs,
            new RecordingTelegramOutbound(),
            AchievementServiceFactory::make($config, $pdo, $texts),
        );

        $user = $users->findByTelegramId(71_004);
        self::assertNotNull($user);

        $bot = Nutgram::fake();
        $materials = $this->materialsStub($config, $pdo, $users, $flows, $texts);
        self::assertTrue(ProgramMemberHandler::handleCallback($bot, $programDeps, $materials, $user, 'prg:fl:' . $programId));

        $methods = [];
        foreach ($bot->getRequestHistory() as $tx) {
            $uri = (string) ($tx['request']->getUri() ?? '');
            if (str_contains($uri, 'sendDocument')) {
                $methods[] = 'document';
            }
            if (str_contains($uri, 'sendPhoto')) {
                $methods[] = 'photo';
            }
        }
        self::assertContains('document', $methods);
        self::assertContains('photo', $methods);
    }

    public function testProgramNotesFlowDoesNotClearProfileFlow(): void
    {
        $pdo = $this->pdo();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $config = $this->config();
        $users = new UserRepository($pdo);
        $flows = new UserFlowRepository($pdo);
        $programs = new ProgramRepository($pdo);
        $songs = new SongRepository($pdo);
        $tg = 71_006;
        $users->create($tg, 'Участник', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $flows->set($tg, ProfileExtendedHandler::FLOW_REAL_NAME, []);

        $deps = ProgramTestDepsFactory::deps(
            $config,
            $pdo,
            $texts,
            $users,
            $flows,
            $programs,
            $songs,
            new RecordingTelegramOutbound(),
            AchievementServiceFactory::make($config, $pdo, $texts),
        );

        $bot = Nutgram::fake();
        $handled = ProgramAdminNotesFilesSupport::handleFlowMessage(
            $bot,
            $deps,
            new AccessControl($config),
            $tg,
            'Имя Фамилия',
            $tg,
        );

        self::assertFalse($handled);
        self::assertSame(ProfileExtendedHandler::FLOW_REAL_NAME, $flows->get($tg)['flow'] ?? null);
    }

    /**
     * @return \App\Handlers\MaterialsDeps
     */
    private function materialsStub(Config $config, \PDO $pdo, UserRepository $users, UserFlowRepository $flows, TextRepository $texts): \App\Handlers\MaterialsDeps
    {
        return \App\Tests\Support\MaterialsTestDeps::build(
            $config,
            $pdo,
            $users,
            $flows,
            new SongRepository($pdo),
            new \App\Repositories\MaterialRepository($pdo),
            $texts,
            new \App\Telegram\InteractiveMenuService(new \App\Repositories\UserOpenMenuRepository($pdo)),
        );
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
            botToken: 't',
            ownerTelegramId: '1',
            conductorTelegramId: '2',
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
            fakeNow: null,
        );
    }
}