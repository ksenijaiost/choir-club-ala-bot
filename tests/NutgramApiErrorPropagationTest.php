<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Repositories\BroadcastRepository;
use App\Repositories\ErrorReportRepository;
use App\Repositories\UserActionRepository;
use App\Repositories\UserRepository;
use App\Services\AdminChatResolver;
use App\Services\BotBlockedService;
use App\Services\BroadcastDeliveryService;
use App\Services\BroadcastKeyboardBuilder;
use App\Services\BroadcastMessageComposer;
use App\Services\ErrorReportService;
use App\Services\TelegramDeliveryReason;
use App\Services\UserRolePresenter;
use App\Support\ErrorLog;
use App\Telegram\NutgramErrorHooks;
use App\Telegram\NutgramOutbound;
use App\Telegram\TrackingTelegramOutbound;
use App\Text\TextRepository;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;

final class NutgramApiErrorPropagationTest extends TestCase
{
    private const CONDUCTOR_TG = 93_101;

    private const BLOCKED_TG = 1008205296;

    private const NEVER_STARTED_TG = 93_102;

    public function testBroadcastDeliveryWithHooksMapsBlockedApiError(): void
    {
        $config = $this->config();
        $pdo = Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $users->create(self::CONDUCTOR_TG, 'Дирижёр', null, UserRole::CONDUCTOR, UserStatus::ACTIVE);
        $users->create(self::BLOCKED_TG, 'Blocked', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);

        $bot = Nutgram::fake(responses: [
            $this->telegramMessageOk(self::CONDUCTOR_TG, 1),
            $this->telegramApiError(403, 'Forbidden: bot was blocked by the user'),
        ]);
        $this->registerErrorHooks($bot, $config, $texts, $pdo);

        $botBlocked = new BotBlockedService($users);
        $outbound = new TrackingTelegramOutbound(new NutgramOutbound($bot), $botBlocked);
        $delivery = $this->deliveryService($config, $pdo, $users, $texts, $outbound);

        $author = $users->findByTelegramId(self::CONDUCTOR_TG);
        self::assertNotNull($author);
        $broadcastId = (new BroadcastRepository($pdo))->createText((int) $author['id'], 'Прод-тест');
        $stats = $delivery->deliverToParticipants($broadcastId, $author);

        self::assertSame(1, $stats['sent']);
        self::assertSame(1, $stats['failed']);
        self::assertSame(
            TelegramDeliveryReason::BLOCKED,
            TelegramDeliveryReason::codeFromRaw($stats['failures'][0]['error_code'] ?? ''),
        );
        self::assertStringContainsString(
            'заблокировал',
            $stats['failures'][0]['reason_label'] ?? '',
        );

        $row = $users->findByTelegramId(self::BLOCKED_TG);
        self::assertNotNull($row);
        self::assertNotEmpty($row['bot_blocked_at']);

        $tz = new \DateTimeZone($config->timezone);
        $day = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
        $log = implode("\n", ErrorLog::tailLines(ErrorLog::pathForDate($day), 80));
        self::assertStringContainsString('broadcast delivery failed', $log);
        self::assertStringContainsString('bot was blocked', $log);
    }

    public function testBroadcastDeliveryWithHooksMapsChatNotFound(): void
    {
        $config = $this->config();
        $pdo = Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $users->create(self::CONDUCTOR_TG, 'Дирижёр', null, UserRole::CONDUCTOR, UserStatus::ACTIVE);
        $users->create(self::NEVER_STARTED_TG, 'Ghost', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);

        $bot = Nutgram::fake(responses: [
            $this->telegramMessageOk(self::CONDUCTOR_TG, 1),
            $this->telegramApiError(400, 'Bad Request: chat not found'),
        ]);
        $this->registerErrorHooks($bot, $config, $texts, $pdo);

        $outbound = new TrackingTelegramOutbound(
            new NutgramOutbound($bot),
            new BotBlockedService($users),
        );
        $delivery = $this->deliveryService($config, $pdo, $users, $texts, $outbound);

        $author = $users->findByTelegramId(self::CONDUCTOR_TG);
        self::assertNotNull($author);
        $broadcastId = (new BroadcastRepository($pdo))->createText((int) $author['id'], 'Прод-тест 2');
        $stats = $delivery->deliverToParticipants($broadcastId, $author);

        self::assertSame(1, $stats['failed']);
        self::assertSame(
            TelegramDeliveryReason::NEVER_STARTED,
            TelegramDeliveryReason::codeFromRaw($stats['failures'][0]['error_code'] ?? ''),
        );
        self::assertStringContainsString(
            'не начинал',
            $stats['failures'][0]['reason_label'] ?? '',
        );
    }

    public function testDirectBotSendWithoutPropagationStillSwallowsApiError(): void
    {
        $config = $this->config();
        $pdo = Connection::make($config);
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');

        $bot = Nutgram::fake(responses: [
            $this->telegramApiError(403, 'Forbidden: bot was blocked by the user'),
            $this->telegramApiError(403, 'Forbidden: bot was blocked by the user'),
        ]);
        $this->registerErrorHooks($bot, $config, $texts, $pdo);

        $message = $bot->sendMessage(text: 'hi', chat_id: self::BLOCKED_TG);
        self::assertNull($message);

        $threw = false;
        try {
            (new NutgramOutbound($bot))->sendMessage(self::BLOCKED_TG, 'hi');
        } catch (TelegramException) {
            $threw = true;
        }
        self::assertTrue($threw);
    }

    public function testRateLimitStillRetriesInsideOutbound(): void
    {
        $config = $this->config();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $pdo = Connection::make($config);

        $bot = Nutgram::fake(responses: [
            $this->telegramApiError(429, 'Too Many Requests: retry after 0', ['retry_after' => 0]),
            $this->telegramMessageOk(self::BLOCKED_TG, 77),
        ]);
        $this->registerErrorHooks($bot, $config, $texts, $pdo);

        $messageId = (new NutgramOutbound($bot))->sendMessage(self::BLOCKED_TG, 'ok');
        self::assertSame(77, $messageId);

        $sendCalls = 0;
        foreach ($bot->getRequestHistory() as $entry) {
            if (str_contains($entry['request']->getUri()->getPath(), 'sendMessage')) {
                $sendCalls++;
            }
        }
        self::assertSame(2, $sendCalls);
    }

    private function deliveryService(
        Config $config,
        \PDO $pdo,
        UserRepository $users,
        TextRepository $texts,
        TrackingTelegramOutbound $outbound,
    ): BroadcastDeliveryService {
        $roles = new UserRolePresenter($texts);

        return new BroadcastDeliveryService(
            $config,
            $users,
            new BroadcastRepository($pdo),
            $texts,
            $roles,
            new BroadcastKeyboardBuilder($texts),
            $outbound,
            new BroadcastMessageComposer($texts, $roles),
        );
    }

    private function registerErrorHooks(Nutgram $bot, Config $config, TextRepository $texts, \PDO $pdo): void
    {
        $users = new UserRepository($pdo);
        NutgramErrorHooks::register(
            $bot,
            $config,
            $texts,
            new ErrorReportService(
                new ErrorReportRepository($pdo),
                new UserActionRepository($pdo),
                $users,
                $texts,
                $config,
                new AdminChatResolver(new \App\Repositories\BotSettingsRepository($pdo), $config),
            ),
        );
    }

    private function telegramApiError(int $errorCode, string $description, array $parameters = []): Response
    {
        $body = [
            'ok' => false,
            'error_code' => $errorCode,
            'description' => $description,
        ];
        if ($parameters !== []) {
            $body['parameters'] = $parameters;
        }

        return new Response(400, [], json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function telegramMessageOk(int $chatId, int $messageId): Response
    {
        return new Response(200, [], json_encode([
            'ok' => true,
            'result' => [
                'message_id' => $messageId,
                'date' => time(),
                'chat' => ['id' => $chatId, 'type' => 'private'],
                'text' => 'ok',
            ],
        ], JSON_THROW_ON_ERROR));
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
}