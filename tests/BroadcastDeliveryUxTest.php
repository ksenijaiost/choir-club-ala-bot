<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Handlers\BroadcastRecipientHandler;
use App\Handlers\BroadcastWizardHandler;
use App\Repositories\BotSettingsRepository;
use App\Repositories\BroadcastRepository;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserOpenMenuRepository;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Services\AdminChatResolver;
use App\Services\BroadcastDeliveryService;
use App\Services\BroadcastKeyboardBuilder;
use App\Services\BroadcastMessageComposer;
use App\Services\BroadcastStatusPresenter;
use App\Services\TelegramDeliveryReason;
use App\Services\UserRolePresenter;
use App\Support\ErrorLog;
use App\Telegram\FlowStepCleanup;
use App\Telegram\GroupFlowSession;
use App\Telegram\InteractiveMenuService;
use App\Telegram\TelegramOutbound;
use App\Tests\Support\RecordingTelegramOutbound;
use App\Tests\Support\ThrowingRecordingTelegramOutbound;
use App\Text\TextRepository;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\RunningMode\RunningMode;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Properties\UpdateType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User;

final class BroadcastDeliveryUxTest extends TestCase
{
    private const CONDUCTOR_TG = 92_101;

    private const MEMBER_TG = 92_102;

    private const BLOCKED_TG = 1008205296;

    private const ADMIN_CHAT = -100_9210;

    public function testAdminChatKindMenuLockedAfterTextChoice(): void
    {
        $deps = $this->buildDeps();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $user = $deps['users']->findByTelegramId(self::CONDUCTOR_TG);
        self::assertNotNull($user);
        $access = new AccessControl($this->config(), new AdminChatResolver(new BotSettingsRepository($deps['pdo']), $this->config()));

        $bot = $this->fakeGroupBot(self::CONDUCTOR_TG, self::ADMIN_CHAT);
        $ctx = [
            'step' => 'kind',
            GroupFlowSession::CTX_CHAT => self::ADMIN_CHAT,
            GroupFlowSession::CTX_OWNER => self::CONDUCTOR_TG,
            'wizard_message_id' => 50,
        ];
        $deps['flows']->set(self::CONDUCTOR_TG, BroadcastWizardHandler::FLOW, $ctx);
        $deps['handlerDeps']->interactiveMenus->recordOpen(self::CONDUCTOR_TG, self::ADMIN_CHAT, 50);
        $this->hearAdminChatCallback($bot, self::CONDUCTOR_TG, 'bc:w:kt:t', 50);

        BroadcastWizardHandler::handleCallback($bot, $deps['handlerDeps'], $access, $user, 'bc:w:kt:t');

        $lockedText = $texts->get('broadcast.wizard_kind_locked_text');
        $locked = false;
        foreach ($bot->getRequestHistory() as $entry) {
            $path = $entry['request']->getUri()->getPath();
            if (!str_contains($path, 'editMessageText') && !str_contains($path, 'editMessageReplyMarkup')) {
                continue;
            }
            $raw = (string) $entry['request']->getBody();
            if (str_contains($raw, $lockedText)) {
                $locked = true;
            }
        }
        self::assertTrue($locked, 'kind menu should show locked title without active type buttons');
    }

    public function testAdminChatBodyStepNoDuplicateHintMenu(): void
    {
        $deps = $this->buildDeps();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $user = $deps['users']->findByTelegramId(self::CONDUCTOR_TG);
        self::assertNotNull($user);
        $access = new AccessControl($this->config(), new AdminChatResolver(new BotSettingsRepository($deps['pdo']), $this->config()));

        $bot = $this->fakeGroupBot(self::CONDUCTOR_TG, self::ADMIN_CHAT);
        $ctx = [
            'step' => 'kind',
            GroupFlowSession::CTX_CHAT => self::ADMIN_CHAT,
            GroupFlowSession::CTX_OWNER => self::CONDUCTOR_TG,
            'wizard_message_id' => 50,
        ];
        $deps['flows']->set(self::CONDUCTOR_TG, BroadcastWizardHandler::FLOW, $ctx);
        $this->hearAdminChatCallback($bot, self::CONDUCTOR_TG, 'bc:w:kt:t', 50);

        BroadcastWizardHandler::handleCallback($bot, $deps['handlerDeps'], $access, $user, 'bc:w:kt:t');

        $hintOnlyMenu = false;
        foreach ($bot->getRequestHistory() as $entry) {
            if (!str_contains($entry['request']->getUri()->getPath(), 'sendMessage')) {
                continue;
            }
            $data = json_decode((string) $entry['request']->getBody(), true);
            if (!is_array($data)) {
                continue;
            }
            if (($data['text'] ?? '') === $texts->get('broadcast.wizard_group_step_hint')
                && isset($data['reply_markup'])
            ) {
                $hintOnlyMenu = true;
            }
        }
        self::assertFalse($hintOnlyMenu);
    }

    public function testAdminChatPreviewSentAsNewMessageAfterText(): void
    {
        $deps = $this->buildDeps();
        $user = $deps['users']->findByTelegramId(self::CONDUCTOR_TG);
        self::assertNotNull($user);
        $access = new AccessControl($this->config());

        $bot = $this->fakeGroupBot(self::CONDUCTOR_TG, self::ADMIN_CHAT);
        $ctx = [
            'step' => 'body',
            'kind' => BroadcastRepository::KIND_TEXT,
            'wizard_message_id' => 60,
            GroupFlowSession::CTX_CHAT => self::ADMIN_CHAT,
            GroupFlowSession::CTX_OWNER => self::CONDUCTOR_TG,
            FlowStepCleanup::CTX_PROMPTS => [['chat_id' => self::ADMIN_CHAT, 'message_id' => 61]],
        ];
        $deps['flows']->set(self::CONDUCTOR_TG, BroadcastWizardHandler::FLOW, $ctx);

        $this->hearGroupText($bot, self::CONDUCTOR_TG, self::ADMIN_CHAT, 62, 'Текст рассылки');
        $handled = BroadcastWizardHandler::handleFlowMessage(
            $bot,
            $deps['handlerDeps'],
            $access,
            self::CONDUCTOR_TG,
            'Текст рассылки',
            self::ADMIN_CHAT,
        );
        self::assertTrue($handled);

        $deletedPrompt = false;
        $previewSent = false;
        foreach ($bot->getRequestHistory() as $entry) {
            $path = $entry['request']->getUri()->getPath();
            $raw = (string) $entry['request']->getBody();
            if (str_contains($path, 'deleteMessage') && str_contains($raw, '"message_id":61')) {
                $deletedPrompt = true;
            }
            if (str_contains($path, 'sendMessage')
                && str_contains($raw, 'Предпросмотр рассылки')
                && str_contains($raw, 'Текст рассылки')
            ) {
                $previewSent = true;
            }
        }
        self::assertTrue($deletedPrompt);
        self::assertTrue($previewSent);
        $state = $deps['flows']->get(self::CONDUCTOR_TG);
        self::assertGreaterThan(60, (int) ($state['context']['wizard_message_id'] ?? 0));
    }

    public function testDeliveryDisablesLinkPreview(): void
    {
        $deps = $this->buildDeps();
        $author = $deps['users']->findByTelegramId(self::CONDUCTOR_TG);
        self::assertNotNull($author);
        $id = $deps['broadcasts']->createText((int) $author['id'], '<a href="https://example.com">link</a>');
        $deps['delivery']->deliverToParticipants($id, $author);
        foreach ($deps['outbound']->messages as $row) {
            self::assertTrue($row['disable_link_preview']);
        }
    }

    public function testRecipientReadRedrawUsesHtmlWithoutPreview(): void
    {
        $deps = $this->buildDeps();
        $author = $deps['users']->findByTelegramId(self::CONDUCTOR_TG);
        $member = $deps['users']->findByTelegramId(self::MEMBER_TG);
        self::assertNotNull($author);
        self::assertNotNull($member);
        $html = '<b>Жирный</b>';
        $id = $deps['broadcasts']->createText((int) $author['id'], $html);
        $deps['broadcasts']->addRecipient($id, (int) $member['id']);
        $broadcast = $deps['broadcasts']->find($id);
        self::assertNotNull($broadcast);

        $bot = Nutgram::fake();
        $bot->setCommonUser($this->user(self::MEMBER_TG));
        $bot->hearUpdateType(UpdateType::CALLBACK_QUERY, [
            'id' => '1',
            'data' => 'bc:rd:' . $id,
            'from' => ['id' => self::MEMBER_TG, 'is_bot' => false, 'first_name' => 'M'],
            'message' => [
                'message_id' => 80,
                'date' => 1_703_892_479,
                'chat' => ['id' => self::MEMBER_TG, 'type' => ChatType::PRIVATE->value],
            ],
        ]);
        $this->syncBotUpdate($bot);

        BroadcastRecipientHandler::handleCallback($bot, $deps['handlerDeps'], $member, 'bc:rd:' . $id);

        $found = false;
        foreach ($bot->getRequestHistory() as $entry) {
            if (!str_contains($entry['request']->getUri()->getPath(), 'editMessageText')) {
                continue;
            }
            $raw = (string) $entry['request']->getBody();
            if (str_contains($raw, 'HTML') && str_contains($raw, '<b>Жирный</b>') && str_contains($raw, 'is_disabled')) {
                $found = true;
            }
        }
        self::assertTrue($found);
    }

    public function testDeliveryFailureStoresDetailAndLogs(): void
    {
        $config = $this->config();
        $outbound = new ThrowingRecordingTelegramOutbound(
            self::BLOCKED_TG,
            'Bad Request: BUTTON_URL_INVALID',
            400,
        );
        $deps = $this->buildDeps($outbound);
        $deps['users']->create(self::BLOCKED_TG, 'Fail', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $author = $deps['users']->findByTelegramId(self::CONDUCTOR_TG);
        self::assertNotNull($author);
        $member = $deps['users']->findByTelegramId(self::BLOCKED_TG);
        self::assertNotNull($member);

        $id = $deps['broadcasts']->createText((int) $author['id'], 'Тест');
        $stats = $deps['delivery']->deliverToParticipants($id, $author);
        self::assertSame(1, $stats['failed']);

        $rows = $deps['broadcasts']->listRecipients($id);
        $failRow = null;
        foreach ($rows as $row) {
            if ((int) ($row['user_id'] ?? 0) === (int) $member['id']) {
                $failRow = $row;
                break;
            }
        }
        self::assertNotNull($failRow);
        self::assertStringContainsString('other:', (string) ($failRow['delivery_error'] ?? ''));
        self::assertStringContainsString('BUTTON_URL_INVALID', (string) ($failRow['delivery_error'] ?? ''));

        $label = TelegramDeliveryReason::label(
            TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json'),
            (string) $failRow['delivery_error'],
        );
        self::assertStringContainsString('BUTTON_URL_INVALID', $label);

        $tz = new \DateTimeZone($config->timezone);
        $day = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
        $lines = ErrorLog::tailLines(ErrorLog::pathForDate($day), 50);
        $joined = implode("\n", $lines);
        self::assertStringContainsString('broadcast delivery failed', $joined);
        self::assertStringContainsString('broadcast_id=' . $id, $joined);
    }

    public function testRedeliverOnlyFailedRecipients(): void
    {
        $outbound = new ThrowingRecordingTelegramOutbound(self::BLOCKED_TG);
        $deps = $this->buildDeps($outbound);
        $deps['users']->create(self::BLOCKED_TG, 'Blocked', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $author = $deps['users']->findByTelegramId(self::CONDUCTOR_TG);
        self::assertNotNull($author);

        $id = $deps['broadcasts']->createText((int) $author['id'], 'Повтор');
        $deps['delivery']->deliverToParticipants($id, $author);
        $recorded = $outbound->recordedMessages();
        $countBefore = count($recorded);

        $memberCountBefore = count(array_filter(
            $recorded,
            static fn (array $m): bool => $m['chat_id'] === self::MEMBER_TG,
        ));

        $stats = $deps['delivery']->redeliverFailed($id, $author);
        self::assertSame(0, $stats['sent']);
        self::assertSame(1, $stats['failed']);

        $recordedAfter = $outbound->recordedMessages();
        $memberCountAfter = count(array_filter(
            $recordedAfter,
            static fn (array $m): bool => $m['chat_id'] === self::MEMBER_TG,
        ));
        self::assertSame($memberCountBefore, $memberCountAfter);
        self::assertSame($countBefore, count($recordedAfter));
    }

    public function testRedeliverBusyGuard(): void
    {
        $deps = $this->buildDeps();
        $author = $deps['users']->findByTelegramId(self::CONDUCTOR_TG);
        self::assertNotNull($author);
        $access = new AccessControl($this->config());
        $id = $deps['broadcasts']->createText((int) $author['id'], 'x');

        $deps['flows']->set(self::CONDUCTOR_TG, BroadcastWizardHandler::FLOW_REDELIVER, ['broadcast_id' => $id]);
        $bot = Nutgram::fake();
        $bot->setCommonUser($this->user(self::CONDUCTOR_TG));
        $this->hearAdminChatCallback($bot, self::CONDUCTOR_TG, 'bc:w:rd:' . $id, 5);

        $before = count($deps['outbound']->messages);
        BroadcastWizardHandler::handleCallback($bot, $deps['handlerDeps'], $access, $author, 'bc:w:rd:' . $id);
        self::assertSame($before, count($deps['outbound']->messages));

        $busyText = $deps['handlerDeps']->texts->get('broadcast.retry_busy');
        $answeredBusy = false;
        foreach ($bot->getRequestHistory() as $entry) {
            if (!str_contains($entry['request']->getUri()->getPath(), 'answerCallbackQuery')) {
                continue;
            }
            $payload = json_decode((string) $entry['request']->getBody(), true);
            if (is_array($payload) && ($payload['text'] ?? '') === $busyText) {
                $answeredBusy = true;
            }
        }
        self::assertTrue($answeredBusy);
    }

    public function testTelegramDeliveryReasonParsesPrefixedOther(): void
    {
        self::assertSame(
            TelegramDeliveryReason::OTHER,
            TelegramDeliveryReason::codeFromRaw('other: Bad Request: foo'),
        );
        self::assertSame(
            TelegramDeliveryReason::BLOCKED,
            TelegramDeliveryReason::codeFromRaw('blocked'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDeps(?TelegramOutbound $outbound = null): array
    {
        $config = $this->config();
        $pdo = Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        (new BotSettingsRepository($pdo))->set('admin_chat_id', (string) self::ADMIN_CHAT);
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $users->create(self::CONDUCTOR_TG, 'Дирижёр', null, UserRole::CONDUCTOR, UserStatus::ACTIVE);
        $users->create(self::MEMBER_TG, 'Участник', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $flows = new UserFlowRepository($pdo);
        $broadcasts = new BroadcastRepository($pdo);
        $rolePresenter = new UserRolePresenter($texts);
        $keyboards = new BroadcastKeyboardBuilder($texts);
        $outbound ??= new RecordingTelegramOutbound();
        $composer = new BroadcastMessageComposer($texts, $rolePresenter);
        $delivery = new BroadcastDeliveryService($config, $users, $broadcasts, $texts, $rolePresenter, $keyboards, $outbound, $composer);
        $handlerDeps = new \App\Handlers\BroadcastDeps(
            $config,
            $users,
            $broadcasts,
            $flows,
            $texts,
            new InteractiveMenuService(new UserOpenMenuRepository($pdo)),
            $delivery,
            $composer,
            new BroadcastStatusPresenter($texts, $broadcasts, $users),
            $keyboards,
            $rolePresenter,
            $outbound,
        );

        return [
            'pdo' => $pdo,
            'users' => $users,
            'broadcasts' => $broadcasts,
            'flows' => $flows,
            'handlerDeps' => $handlerDeps,
            'delivery' => $delivery,
            'outbound' => $outbound,
        ];
    }

    private function config(): Config
    {
        return new Config(
            botToken: 'test-token',
            ownerTelegramId: '1',
            conductorTelegramId: (string) self::CONDUCTOR_TG,
            adminChatId: (string) self::ADMIN_CHAT,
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

    private function fakeGroupBot(int $telegramId, int $chatId): Nutgram
    {
        $bot = Nutgram::fake();
        $user = new User();
        $user->id = $telegramId;
        $user->is_bot = false;
        $user->first_name = 'Тест';
        $bot->setCommonUser($user);
        $chat = new Chat();
        $chat->id = $chatId;
        $chat->type = ChatType::SUPERGROUP;
        $bot->setCommonChat($chat);

        return $bot;
    }

    private function user(int $telegramId): User
    {
        $user = new User();
        $user->id = $telegramId;
        $user->is_bot = false;
        $user->first_name = 'Test';

        return $user;
    }

    private function hearGroupText(Nutgram $bot, int $telegramId, int $chatId, int $messageId, string $text): void
    {
        $bot->hearUpdateType(UpdateType::MESSAGE, [
            'message_id' => $messageId,
            'date' => 1_703_892_479,
            'text' => $text,
            'chat' => ['id' => $chatId, 'type' => ChatType::SUPERGROUP->value],
            'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'T'],
        ]);
        $this->syncBotUpdate($bot);
    }

    private function hearAdminChatCallback(Nutgram $bot, int $telegramId, string $data, int $messageId): void
    {
        $bot->hearUpdateType(UpdateType::CALLBACK_QUERY, [
            'id' => '1',
            'data' => $data,
            'from' => ['id' => $telegramId, 'is_bot' => false, 'first_name' => 'T'],
            'message' => [
                'message_id' => $messageId,
                'date' => 1_703_892_479,
                'chat' => ['id' => self::ADMIN_CHAT, 'type' => ChatType::SUPERGROUP->value],
            ],
        ]);
        $this->syncBotUpdate($bot);
    }

    private function syncBotUpdate(Nutgram $bot): void
    {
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