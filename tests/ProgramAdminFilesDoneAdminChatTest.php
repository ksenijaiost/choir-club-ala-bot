<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Handlers\ProgramCallbackHandler;
use App\Repositories\ProgramFileRepository;
use App\Repositories\ProgramRepository;
use App\Repositories\SongRepository;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserOpenMenuRepository;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Tests\Support\AchievementServiceFactory;
use App\Tests\Support\MaterialsTestDeps;
use App\Tests\Support\ProgramTestDepsFactory;
use App\Tests\Support\RecordingTelegramOutbound;
use App\Text\TextRepository;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\RunningMode\RunningMode;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\Common\Update;
use SergiX44\Nutgram\Telegram\Types\Media\Document;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
use SergiX44\Nutgram\Telegram\Types\User\User;

final class ProgramAdminFilesDoneAdminChatTest extends TestCase
{
    private const ADMIN_CHAT_ID = -10091001;
    private const ADMIN_TG = 91_001;

    public function testDoneWorksAfterZeroFiles(): void
    {
        $this->assertDoneAccepted(0);
    }

    public function testDoneWorksAfterOneFile(): void
    {
        $this->assertDoneAccepted(1);
    }

    public function testDoneWorksAfterSeveralFiles(): void
    {
        $this->assertDoneAccepted(3);
    }

    private function assertDoneAccepted(int $fileCount): void
    {
        $config = $this->config();
        $pdo = Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $flows = new UserFlowRepository($pdo);
        $programs = new ProgramRepository($pdo);
        $songs = new SongRepository($pdo);
        $users->create(self::ADMIN_TG, 'Админ', 'tenor', UserRole::ADMIN, UserStatus::ACTIVE);
        $actor = $users->findByTelegramId(self::ADMIN_TG);
        self::assertNotNull($actor);
        $programId = $programs->create('Концерт', (int) $actor['id'], null);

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
        $materials = MaterialsTestDeps::build(
            $config,
            $pdo,
            $users,
            $flows,
            $songs,
            new \App\Repositories\MaterialRepository($pdo),
            $texts,
            $deps->interactiveMenus,
        );
        $access = new AccessControl($config);

        $bot = $this->groupBot();
        $bot->setCommonUser($this->user());
        $this->setChat($bot);

        $deps->interactiveMenus->recordOpen(self::ADMIN_TG, self::ADMIN_CHAT_ID, 10);
        $this->hearCallback($bot, 'prg:afa:' . $programId, 10);
        ProgramCallbackHandler::handle($bot, $deps, $materials, $access, $actor, 'prg:afa:' . $programId);

        for ($i = 0; $i < $fileCount; $i++) {
            \App\Handlers\ProgramAdminNotesFilesSupport::handleMediaMessage(
                $bot,
                $deps,
                $access,
                $this->documentMessage('fid' . $i, 'u' . $i),
                self::ADMIN_TG,
                self::ADMIN_CHAT_ID,
            );
        }

        self::assertSame($fileCount, (new ProgramFileRepository($pdo, $programs))->countForProgram($programId));

        $open = (new UserOpenMenuRepository($pdo))->find(self::ADMIN_TG, self::ADMIN_CHAT_ID);
        self::assertNotNull($open);
        $doneMessageId = (int) $open['message_id'];
        self::assertGreaterThan(0, $doneMessageId);

        $this->hearCallback($bot, 'prg:afdn:' . $programId, $doneMessageId);
        ProgramCallbackHandler::handle($bot, $deps, $materials, $access, $actor, 'prg:afdn:' . $programId);

        $stale = false;
        $doneHandled = false;
        foreach ($bot->getRequestHistory() as $entry) {
            $body = (string) $entry['request']->getBody();
            if (str_contains($body, $texts->get('common.unavailable'))) {
                $stale = true;
            }
            if (str_contains($body, $texts->get('programs.files_list_header', ['title' => 'Концерт']))
                || str_contains($body, 'Файлы программы')
            ) {
                $doneHandled = true;
            }
        }
        self::assertFalse($stale);
        self::assertTrue($doneHandled);
    }

    private function documentMessage(string $fileId, string $unique): Message
    {
        $doc = new Document();
        $doc->file_id = $fileId;
        $doc->file_unique_id = $unique;
        $doc->file_name = $fileId . '.pdf';
        $message = new Message();
        $message->message_id = random_int(1000, 9000);
        $message->date = time();
        $message->document = $doc;
        $chat = new Chat();
        $chat->id = self::ADMIN_CHAT_ID;
        $chat->type = ChatType::SUPERGROUP;
        $message->chat = $chat;

        return $message;
    }

    private function hearCallback(Nutgram $bot, string $data, int $messageId): void
    {
        $bot->hearUpdateType(UpdateType::CALLBACK_QUERY, [
            'id' => '1',
            'data' => $data,
            'from' => ['id' => self::ADMIN_TG, 'is_bot' => false, 'first_name' => 'T'],
            'message' => [
                'message_id' => $messageId,
                'date' => 1_703_892_479,
                'chat' => ['id' => self::ADMIN_CHAT_ID, 'type' => ChatType::SUPERGROUP->value],
            ],
        ]);
        $mode = $bot->getContainer()->get(RunningMode::class);
        $modeRef = new \ReflectionObject($mode);
        $updateProp = $modeRef->getProperty('update');
        $updateProp->setAccessible(true);
        $update = $updateProp->getValue($mode);
        self::assertInstanceOf(Update::class, $update);
        $botRef = new \ReflectionObject($bot);
        $botUpdate = $botRef->getProperty('update');
        $botUpdate->setAccessible(true);
        $botUpdate->setValue($bot, $update);
    }

    private function groupBot(): Nutgram
    {
        $bot = Nutgram::fake();
        $chat = new Chat();
        $chat->id = self::ADMIN_CHAT_ID;
        $chat->type = ChatType::SUPERGROUP;
        $bot->setCommonChat($chat);

        return $bot;
    }

    private function setChat(Nutgram $bot): void
    {
        $chat = new Chat();
        $chat->id = self::ADMIN_CHAT_ID;
        $chat->type = ChatType::SUPERGROUP;
        $bot->setCommonChat($chat);
    }

    private function user(): User
    {
        $user = new User();
        $user->id = self::ADMIN_TG;
        $user->is_bot = false;
        $user->first_name = 'Админ';

        return $user;
    }

    private function config(): Config
    {
        return new Config(
            botToken: 't',
            ownerTelegramId: '1',
            conductorTelegramId: '',
            adminChatId: (string) self::ADMIN_CHAT_ID,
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
