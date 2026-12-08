<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Handlers\MembersAdminHandler;
use App\Handlers\MyChatMemberHandler;
use App\Repositories\UserRepository;
use App\Services\BotBlockedPresenter;
use App\Services\BotBlockedService;
use App\Services\BroadcastDeliveryService;
use App\Services\BroadcastKeyboardBuilder;
use App\Services\BroadcastMessageComposer;
use App\Services\TelegramDeliveryReason;
use App\Services\UserRolePresenter;
use App\Repositories\BroadcastRepository;
use App\Telegram\TrackingTelegramOutbound;
use App\Tests\Support\ThrowingRecordingTelegramOutbound;
use App\Text\TextRepository;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\RunningMode\RunningMode;
use SergiX44\Nutgram\Telegram\Properties\ChatMemberStatus;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;

final class BotBlockedTest extends TestCase
{
    private const MEMBER_TG = 42_001;

    private const CONDUCTOR_TG = 42_002;

    private const BLOCKED_TG = 1008205296;

    public function testMigration031Exists(): void
    {
        $root = dirname(__DIR__) . '/migrations';
        self::assertFileExists($root . '/mysql/031_bot_blocked_at.sql');
        self::assertFileExists($root . '/sqlite/031_bot_blocked_at.sql');
    }

    public function testBlockedDeliverySetsBotBlockedAt(): void
    {
        $config = $this->config();
        $pdo = Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $users->create(self::CONDUCTOR_TG, 'Дирижёр', null, UserRole::CONDUCTOR, UserStatus::ACTIVE);
        $users->create(self::BLOCKED_TG, 'Blocked', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $botBlocked = new BotBlockedService($users);
        $inner = new ThrowingRecordingTelegramOutbound(self::BLOCKED_TG);
        $outbound = new TrackingTelegramOutbound($inner, $botBlocked);
        $delivery = new BroadcastDeliveryService(
            $config,
            $users,
            new BroadcastRepository($pdo),
            $texts,
            new UserRolePresenter($texts),
            new BroadcastKeyboardBuilder($texts),
            $outbound,
            new BroadcastMessageComposer($texts, new UserRolePresenter($texts)),
        );
        $author = $users->findByTelegramId(self::CONDUCTOR_TG);
        self::assertNotNull($author);
        $broadcastId = (new BroadcastRepository($pdo))->createText((int) $author['id'], 'Тест');
        $stats = $delivery->deliverToParticipants($broadcastId, $author);
        self::assertSame(1, $stats['failed']);
        self::assertSame(
            TelegramDeliveryReason::BLOCKED,
            TelegramDeliveryReason::codeFromRaw($stats['failures'][0]['error_code'] ?? ''),
        );

        $blockedUser = $users->findByTelegramId(self::BLOCKED_TG);
        self::assertNotNull($blockedUser);
        self::assertNotEmpty($blockedUser['bot_blocked_at']);
    }

    public function testMyChatMemberKickedAndMember(): void
    {
        $pdo = Connection::make($this->config());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $users->create(self::MEMBER_TG, 'Участник', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $botBlocked = new BotBlockedService($users);

        $bot = Nutgram::fake();
        $this->hearMyChatMember($bot, self::MEMBER_TG, ChatMemberStatus::KICKED->value);
        MyChatMemberHandler::handle($bot, $botBlocked);
        $row = $users->findByTelegramId(self::MEMBER_TG);
        self::assertNotNull($row);
        self::assertNotEmpty($row['bot_blocked_at']);

        $this->hearMyChatMember($bot, self::MEMBER_TG, ChatMemberStatus::MEMBER->value);
        MyChatMemberHandler::handle($bot, $botBlocked);
        $row = $users->findByTelegramId(self::MEMBER_TG);
        self::assertNotNull($row);
        self::assertNull($row['bot_blocked_at']);
    }

    public function testMemberListAndCardShowBotBlockedMark(): void
    {
        $config = $this->config();
        $pdo = Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $userId = $users->create(self::MEMBER_TG, 'Анна', 'soprano_1', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->setBotBlockedAt($userId);
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $presenter = new BotBlockedPresenter($texts, $config);
        self::assertSame('⛔ ', $presenter->listNamePrefix($users->findById($userId) ?? []));
        self::assertStringContainsString('⛔', $presenter->memberCardLine($users->findById($userId) ?? []));

        $bot = Nutgram::fake();
        $lines = [];
        $bot->onCommand('capture', static function (Nutgram $bot) use (&$lines): void {
            $lines[] = $bot->message()?->text ?? '';
        });
        MembersAdminHandler::sendMemberList(
            $bot,
            $texts,
            $users,
            new \App\Telegram\InteractiveMenuService(new \App\Repositories\UserOpenMenuRepository($pdo)),
            self::CONDUCTOR_TG,
            'all',
            0,
            null,
            $presenter,
        );
        $history = $bot->getRequestHistory();
        self::assertNotEmpty($history);
        $foundMark = false;
        foreach ($history as $entry) {
            $body = (string) $entry['request']->getBody();
            if (str_contains($body, '⛔')) {
                $foundMark = true;
            }
        }
        self::assertTrue($foundMark);
    }

    private function config(): Config
    {
        return new Config(
            botToken: 'test-token',
            ownerTelegramId: '1',
            conductorTelegramId: (string) self::CONDUCTOR_TG,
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

    private function hearMyChatMember(Nutgram $bot, int $telegramId, string $newStatus): void
    {
        $bot->hearUpdateType(UpdateType::MY_CHAT_MEMBER, [
            'chat' => ['id' => $telegramId, 'type' => ChatType::PRIVATE->value],
            'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'T'],
            'date' => 1_703_892_479,
            'old_chat_member' => ['user' => ['id' => $telegramId], 'status' => ChatMemberStatus::MEMBER->value],
            'new_chat_member' => ['user' => ['id' => $telegramId], 'status' => $newStatus],
        ]);
        $mode = $bot->getContainer()->get(RunningMode::class);
        $modeRef = new \ReflectionObject($mode);
        $updateProp = $modeRef->getProperty('update');
        $updateProp->setAccessible(true);
        $botRef = new \ReflectionObject($bot);
        $botUpdate = $botRef->getProperty('update');
        $botUpdate->setAccessible(true);
        $botUpdate->setValue($bot, $updateProp->getValue($mode));
    }
}