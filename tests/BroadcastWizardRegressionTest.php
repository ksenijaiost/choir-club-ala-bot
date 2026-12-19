<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Handlers\BroadcastWizardHandler;
use App\Handlers\HandlerRegistry;
use App\Handlers\ProgramAdminHandler;
use App\Repositories\BotSettingsRepository;
use App\Repositories\BroadcastRepository;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserOpenMenuRepository;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Services\BroadcastDeliveryService;
use App\Services\BroadcastKeyboardBuilder;
use App\Services\BroadcastMessageComposer;
use App\Services\BroadcastStatusPresenter;
use App\Services\UserRolePresenter;
use App\Telegram\FlowStepCleanup;
use App\Telegram\GroupFlowSession;
use App\Telegram\InteractiveMenuService;
use App\Tests\Support\RecordingTelegramOutbound;
use App\Text\TextRepository;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User;

final class BroadcastWizardRegressionTest extends TestCase
{
    private const CONDUCTOR_TG = 91_001;

    private const ADMIN_CHAT = -100_9101;

    public function testPrivateTextFlowReachesPreviewAndRepeatText(): void
    {
        $deps = $this->buildDeps();
        $user = $deps['users']->findByTelegramId(self::CONDUCTOR_TG);
        self::assertNotNull($user);
        $bot = Nutgram::fake();
        $bot->setCommonUser($this->user(self::CONDUCTOR_TG));

        BroadcastWizardHandler::start($bot, $deps['handlerDeps'], $deps['access'], $user);
        $deps['flows']->set(self::CONDUCTOR_TG, BroadcastWizardHandler::FLOW, [
            'step' => 'body',
            'kind' => BroadcastRepository::KIND_TEXT,
        ]);

        $handled = BroadcastWizardHandler::handleFlowMessage(
            $bot,
            $deps['handlerDeps'],
            $deps['access'],
            self::CONDUCTOR_TG,
            "Строка 1\nСтрока 2",
        );
        self::assertTrue($handled);
        $state = $deps['flows']->get(self::CONDUCTOR_TG);
        self::assertSame('preview', $state['context']['step'] ?? null);

        $handledAgain = BroadcastWizardHandler::handleFlowMessage(
            $bot,
            $deps['handlerDeps'],
            $deps['access'],
            self::CONDUCTOR_TG,
            'Обновлённый текст',
        );
        self::assertTrue($handledAgain);
        self::assertSame('preview', $deps['flows']->get(self::CONDUCTOR_TG)['context']['step'] ?? null);
    }

    public function testFormattedBodyStoredAndDelivered(): void
    {
        $deps = $this->buildDeps();
        $html = '<b>Жирный</b> <a href="https://2gis.kz">2ГИС</a>';
        $deps['flows']->set(self::CONDUCTOR_TG, BroadcastWizardHandler::FLOW, [
            'step' => 'body',
            'kind' => BroadcastRepository::KIND_TEXT,
        ]);
        $bot = Nutgram::fake();
        $bot->setCommonUser($this->user(self::CONDUCTOR_TG));

        $handled = BroadcastWizardHandler::handleFlowMessage(
            $bot,
            $deps['handlerDeps'],
            $deps['access'],
            self::CONDUCTOR_TG,
            'Жирный 2ГИС',
            self::CONDUCTOR_TG,
            $html,
        );
        self::assertTrue($handled);
        self::assertSame($html, $deps['flows']->get(self::CONDUCTOR_TG)['context']['text'] ?? '');

        $author = $deps['users']->findByTelegramId(self::CONDUCTOR_TG);
        self::assertNotNull($author);
        $id = $deps['broadcasts']->createText((int) $author['id'], $html);
        $deps['delivery']->deliverToParticipants($id, $author);
        $last = $deps['outbound']->messages[array_key_last($deps['outbound']->messages)];
        self::assertStringContainsString('<b>Жирный</b>', $last['text']);
        self::assertSame('HTML', $last['parse_mode']);
    }

    public function testAdminChatWizardRegistersInteractiveMenu(): void
    {
        $config = $this->testConfig();
        $pdo = Connection::make($config);
        $deps = $this->buildDeps($pdo, $config);
        (new BotSettingsRepository($pdo))->set('admin_chat_id', (string) self::ADMIN_CHAT);
        $user = $deps['users']->findByTelegramId(self::CONDUCTOR_TG);
        self::assertNotNull($user);
        $access = new AccessControl(
            $config,
            new \App\Services\AdminChatResolver(new BotSettingsRepository($pdo), $config),
        );
        $bot = $this->fakeGroupBot(self::CONDUCTOR_TG, self::ADMIN_CHAT);

        BroadcastWizardHandler::start($bot, $deps['handlerDeps'], $access, $user, self::ADMIN_CHAT, 77);

        $openMenus = new UserOpenMenuRepository($pdo);
        self::assertNotNull($openMenus->find(self::CONDUCTOR_TG, self::ADMIN_CHAT));
        $state = $deps['flows']->get(self::CONDUCTOR_TG);
        self::assertGreaterThan(0, (int) ($state['context']['wizard_message_id'] ?? 0));
    }

    public function testProgramCreateCancelOnPromptClearsFlow(): void
    {
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $config = $this->testConfig();
        $pdo = Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        (new BotSettingsRepository($pdo))->set('admin_chat_id', (string) self::ADMIN_CHAT);
        $users = new UserRepository($pdo);
        $users->upsertConductor(self::CONDUCTOR_TG, 'Дирижёр');
        $flows = new UserFlowRepository($pdo);
        $menus = new InteractiveMenuService(new UserOpenMenuRepository($pdo));

        $bot = $this->fakeGroupBot(self::CONDUCTOR_TG, self::ADMIN_CHAT);
        $access = new AccessControl($config);
        $actor = $users->findByTelegramId(self::CONDUCTOR_TG);
        self::assertNotNull($actor);

        $ctx = [];
        GroupFlowSession::bindGroup($ctx, self::ADMIN_CHAT, self::CONDUCTOR_TG, 1);
        GroupFlowSession::sendTextPrompt(
            $bot,
            $texts,
            $texts->get('programs.prompt_create_title'),
            $ctx,
            'prg:cn',
            $menus,
            self::CONDUCTOR_TG,
        );
        $flows->set(self::CONDUCTOR_TG, ProgramAdminHandler::FLOW_CREATE_TITLE, $ctx);

        $promptId = (int) (($ctx[FlowStepCleanup::CTX_PROMPTS][0]['message_id'] ?? 0));
        self::assertGreaterThan(0, $promptId);
        $menus->recordOpen(self::CONDUCTOR_TG, self::ADMIN_CHAT, $promptId);

        ProgramAdminHandler::handleCallback($bot, $this->programDeps($pdo, $texts), $access, $actor, 'prg:cn');

        self::assertNull($flows->get(self::CONDUCTOR_TG));
    }

    public function testAdminBroadcastDoesNotOverwritePrivateWizard(): void
    {
        $deps = $this->buildDeps();
        $user = $deps['users']->findByTelegramId(self::CONDUCTOR_TG);
        self::assertNotNull($user);

        $deps['flows']->set(self::CONDUCTOR_TG, BroadcastWizardHandler::FLOW, [
            'step' => 'body',
            'kind' => BroadcastRepository::KIND_TEXT,
            'text' => 'Черновик',
        ]);

        $bot = Nutgram::fake();
        $bot->setCommonUser($this->user(self::CONDUCTOR_TG));
        $chat = new Chat();
        $chat->id = self::ADMIN_CHAT;
        $chat->type = ChatType::SUPERGROUP;
        $bot->setCommonChat($chat);

        BroadcastWizardHandler::start($bot, $deps['handlerDeps'], $deps['access'], $user, self::ADMIN_CHAT, 10);

        $state = $deps['flows']->get(self::CONDUCTOR_TG);
        self::assertSame('Черновик', $state['context']['text'] ?? null);
        self::assertNotSame('kind', $state['context']['step'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @return array<string, mixed>
     */
    private function buildDeps(?\PDO $pdo = null, ?Config $config = null): array
    {
        $config ??= $this->testConfig();
        $pdo ??= Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $users->create(self::CONDUCTOR_TG, 'Дирижёр', 'tenor', UserRole::CONDUCTOR, UserStatus::ACTIVE);
        $users->create(91_002, 'Участник', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $flows = new UserFlowRepository($pdo);
        $broadcasts = new BroadcastRepository($pdo);
        $outbound = new RecordingTelegramOutbound();
        $access = new AccessControl($config);
        $rolePresenter = new UserRolePresenter($texts);
        $keyboards = new BroadcastKeyboardBuilder($texts);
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
            'users' => $users,
            'flows' => $flows,
            'broadcasts' => $broadcasts,
            'access' => $access,
            'handlerDeps' => $handlerDeps,
            'outbound' => $outbound,
            'delivery' => $delivery,
        ];
    }

    private function programDeps(\PDO $pdo, TextRepository $texts): \App\Handlers\ProgramDeps
    {
        $users = new UserRepository($pdo);
        $config = $this->testConfig();
        $programs = new \App\Repositories\ProgramRepository($pdo);
        $songs = new \App\Repositories\SongRepository($pdo);
        $programFiles = new \App\Repositories\ProgramFileRepository($pdo, $programs);
        $programMessages = new \App\Services\ProgramMessageBuilder($texts, $programs, $programFiles);

        return new \App\Handlers\ProgramDeps(
            $config,
            $users,
            new UserFlowRepository($pdo),
            $programs,
            $programFiles,
            $songs,
            $programMessages,
            new \App\Services\ProgramDeliveryService(
                $config,
                $users,
                $programs,
                $programMessages,
                $texts,
                new RecordingTelegramOutbound(),
                new \App\Repositories\ProgramNotifyDeliveryRepository($pdo),
            ),
            $texts,
            new InteractiveMenuService(new UserOpenMenuRepository($pdo)),
            \App\Tests\Support\AchievementServiceFactory::make($config, $pdo, $texts),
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

    private function user(int $id): User
    {
        $user = new User();
        $user->id = $id;
        $user->is_bot = false;
        $user->first_name = 'Тест';

        return $user;
    }

    private function testConfig(): Config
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
}