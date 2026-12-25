<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Handlers\HandlerRegistry;
use App\Handlers\ScheduleAdminHandler;
use App\Handlers\ScheduleDeps;
use App\Handlers\ScheduleMemberHandler;
use App\Jobs\ScheduleGenerateJob;
use App\Repositories\BotSettingsRepository;
use App\Repositories\JobDeliveryRepository;
use App\Repositories\RehearsalRepository;
use App\Repositories\ScheduleTemplateRepository;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserOpenMenuRepository;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Services\ScheduleBroadcastService;
use App\Services\ScheduleGenerator;
use App\Services\SchedulePresenter;
use App\Telegram\InteractiveMenuService;
use App\Text\TextRepository;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User;

final class ScheduleAdminRewriteTest extends TestCase
{
    private const ADMIN_CHAT_ID = -10092001;
    private const ADMIN_TG = 92_001;
    private const MEMBER_TG = 92_002;

    public function testUpcomingListIsNextThirtyDaysAscendingIncludingCancelled(): void
    {
        [$pdo, $deps] = $this->boot();
        $repo = $deps->rehearsals;
        $repo->create(null, '2026-12-20 19:00:00', '2026-12-20 21:00:00', 'прошлое');
        $repo->create(null, '2026-12-26 19:00:00', '2026-12-26 21:00:00', 'скоро');
        $cancelled = $repo->create(null, '2026-12-28 19:00:00', '2026-12-28 21:00:00', 'отмена');
        $repo->cancel($cancelled);
        $repo->create(null, '2027-02-01 19:00:00', '2027-02-01 21:00:00', 'далеко');

        $rows = $repo->listUpcomingInRange('2026-12-25 12:00:00', '2027-01-24 12:00:00');
        self::assertCount(2, $rows);
        self::assertSame('2026-12-26 19:00:00', $rows[0]['starts_at']);
        self::assertSame('cancelled', $rows[1]['status']);

        $bot = Nutgram::fake();
        ScheduleAdminHandler::handleCallback(
            $bot,
            $deps->texts,
            $deps->config,
            new AccessControl($deps->config),
            $deps->templates,
            $deps->rehearsals,
            $deps->flows,
            $deps->generator,
            $deps->broadcast,
            $deps->presenter,
            $deps->settings,
            $deps->users,
            $deps->interactiveMenus,
            'sch:adm:list',
            self::ADMIN_TG,
        );
        $body = $this->joinedBodies($bot);
        self::assertStringContainsString('26.12.2026', $body);
        self::assertStringContainsString('отмена', $body);
        self::assertStringNotContainsString('01.02.2027', $body);
        self::assertStringNotContainsString('20.12.2026', $body);
    }

    public function testCronAndMemberViewDoNotGenerateRehearsals(): void
    {
        [$pdo, $deps, $config] = $this->boot();
        $before = (int) $pdo->query('SELECT COUNT(*) FROM rehearsals')->fetchColumn();
        $job = new ScheduleGenerateJob($deps->generator, new JobDeliveryRepository($pdo));
        $result = $job->runIfDue($config);
        self::assertTrue($result['ran']);
        self::assertSame(0, $result['created']);
        self::assertSame($before, (int) $pdo->query('SELECT COUNT(*) FROM rehearsals')->fetchColumn());

        $bot = Nutgram::fake();
        ScheduleMemberHandler::sendUpcoming($bot, $deps->texts, $config, $deps->generator, $deps->presenter);
        self::assertSame($before, (int) $pdo->query('SELECT COUNT(*) FROM rehearsals')->fetchColumn());
    }

    public function testTemplateEditDoesNotTouchExistingRehearsals(): void
    {
        [$pdo, $deps] = $this->boot();
        $templates = $deps->templates->listAll();
        self::assertNotSame([], $templates);
        $tpl = $templates[0];
        $id = $deps->rehearsals->create((int) $tpl['id'], '2026-12-30 19:30:00', '2026-12-30 21:30:00', 'зал');
        $deps->flows->set(self::ADMIN_TG, 'template_address', ['template_id' => (int) $tpl['id']]);
        $bot = Nutgram::fake();
        self::assertTrue(ScheduleAdminHandler::handleFlowMessage(
            $bot,
            $deps->texts,
            $deps->config,
            $deps->rehearsals,
            $deps->templates,
            $deps->flows,
            $deps->generator,
            $deps->broadcast,
            $deps->settings,
            self::ADMIN_TG,
            'Новый зал',
        ));
        $row = $deps->rehearsals->findById($id);
        self::assertNotNull($row);
        self::assertSame('зал', $row['address']);
        self::assertSame('Новый зал', $deps->templates->findById((int) $tpl['id'])['address'] ?? null);
    }

    public function testVacationBulkAddAndBulkEditWithPreview(): void
    {
        [$pdo, $deps] = $this->boot();
        $keep = $deps->rehearsals->create(null, '2026-12-26 19:00:00', '2026-12-26 21:00:00', 'зал');
        $vac = $deps->rehearsals->create(null, '2027-01-05 19:00:00', '2027-01-05 21:00:00', 'зал');
        $bot = Nutgram::fake();
        $access = new AccessControl($deps->config);

        ScheduleAdminHandler::handleCallback(
            $bot,
            $deps->texts,
            $deps->config,
            $access,
            $deps->templates,
            $deps->rehearsals,
            $deps->flows,
            $deps->generator,
            $deps->broadcast,
            $deps->presenter,
            $deps->settings,
            $deps->users,
            $deps->interactiveMenus,
            'sch:adm:vac',
            self::ADMIN_TG,
        );
        self::assertTrue(ScheduleAdminHandler::handleFlowMessage(
            $bot,
            $deps->texts,
            $deps->config,
            $deps->rehearsals,
            $deps->templates,
            $deps->flows,
            $deps->generator,
            $deps->broadcast,
            $deps->settings,
            self::ADMIN_TG,
            '05.01.2027 - 06.01.2027',
            null,
            $access,
            $deps->users,
            $deps->interactiveMenus,
        ));
        self::assertStringContainsString('05.01.2027', $this->joinedBodies($bot));
        ScheduleAdminHandler::handleCallback(
            $bot,
            $deps->texts,
            $deps->config,
            $access,
            $deps->templates,
            $deps->rehearsals,
            $deps->flows,
            $deps->generator,
            $deps->broadcast,
            $deps->presenter,
            $deps->settings,
            $deps->users,
            $deps->interactiveMenus,
            'sch:adm:vac:ok',
            self::ADMIN_TG,
        );
        self::assertSame('cancelled', $deps->rehearsals->findById($vac)['status'] ?? '');
        self::assertSame('scheduled', $deps->rehearsals->findById($keep)['status'] ?? '');
        self::assertStringContainsString('Каникулы', $this->joinedBodies($bot));

        ScheduleAdminHandler::handleCallback(
            $bot, $deps->texts, $deps->config, $access, $deps->templates, $deps->rehearsals, $deps->flows,
            $deps->generator, $deps->broadcast, $deps->presenter, $deps->settings, $deps->users, $deps->interactiveMenus,
            'sch:adm:ba', self::ADMIN_TG,
        );
        ScheduleAdminHandler::handleFlowMessage(
            $bot, $deps->texts, $deps->config, $deps->rehearsals, $deps->templates, $deps->flows,
            $deps->generator, $deps->broadcast, $deps->settings, self::ADMIN_TG, '10.01.2027 – 11.01.2027',
            null, $access, $deps->users, $deps->interactiveMenus,
        );
        ScheduleAdminHandler::handleCallback(
            $bot, $deps->texts, $deps->config, $access, $deps->templates, $deps->rehearsals, $deps->flows,
            $deps->generator, $deps->broadcast, $deps->presenter, $deps->settings, $deps->users, $deps->interactiveMenus,
            'sch:adm:ba:cst', self::ADMIN_TG,
        );
        ScheduleAdminHandler::handleFlowMessage(
            $bot, $deps->texts, $deps->config, $deps->rehearsals, $deps->templates, $deps->flows,
            $deps->generator, $deps->broadcast, $deps->settings, self::ADMIN_TG,
            "10.01.2027 18:00-20:00 | Студия\nбитая строка",
            null, $access, $deps->users, $deps->interactiveMenus,
        );
        self::assertSame('schedule_bulk_add', $deps->flows->get(self::ADMIN_TG)['flow'] ?? '');
        ScheduleAdminHandler::handleFlowMessage(
            $bot, $deps->texts, $deps->config, $deps->rehearsals, $deps->templates, $deps->flows,
            $deps->generator, $deps->broadcast, $deps->settings, self::ADMIN_TG,
            '10.01.2027 18:00-20:00 | Студия',
            null, $access, $deps->users, $deps->interactiveMenus,
        );
        self::assertStringContainsString('Студия', $this->joinedBodies($bot));
        ScheduleAdminHandler::handleCallback(
            $bot, $deps->texts, $deps->config, $access, $deps->templates, $deps->rehearsals, $deps->flows,
            $deps->generator, $deps->broadcast, $deps->presenter, $deps->settings, $deps->users, $deps->interactiveMenus,
            'sch:adm:ba:ok', self::ADMIN_TG,
        );
        $added = $deps->rehearsals->listStartingBetween('2027-01-10 00:00:00', '2027-01-11 00:00:00');
        self::assertCount(1, $added);
        self::assertNull($added[0]['template_id']);

        $tpl = $deps->templates->listActive()[0];
        ScheduleAdminHandler::handleCallback(
            $bot, $deps->texts, $deps->config, $access, $deps->templates, $deps->rehearsals, $deps->flows,
            $deps->generator, $deps->broadcast, $deps->presenter, $deps->settings, $deps->users, $deps->interactiveMenus,
            'sch:adm:ba', self::ADMIN_TG,
        );
        ScheduleAdminHandler::handleFlowMessage(
            $bot, $deps->texts, $deps->config, $deps->rehearsals, $deps->templates, $deps->flows,
            $deps->generator, $deps->broadcast, $deps->settings, self::ADMIN_TG, '01.01.2027 - 14.01.2027',
            null, $access, $deps->users, $deps->interactiveMenus,
        );
        ScheduleAdminHandler::handleCallback(
            $bot, $deps->texts, $deps->config, $access, $deps->templates, $deps->rehearsals, $deps->flows,
            $deps->generator, $deps->broadcast, $deps->presenter, $deps->settings, $deps->users, $deps->interactiveMenus,
            'sch:adm:ba:tpl', self::ADMIN_TG,
        );
        self::assertStringContainsString('Предпросмотр', $this->joinedBodies($bot));
        ScheduleAdminHandler::handleCallback(
            $bot, $deps->texts, $deps->config, $access, $deps->templates, $deps->rehearsals, $deps->flows,
            $deps->generator, $deps->broadcast, $deps->presenter, $deps->settings, $deps->users, $deps->interactiveMenus,
            'sch:adm:ba:ok', self::ADMIN_TG,
        );
        self::assertGreaterThan(0, (int) $pdo->query('SELECT COUNT(*) FROM rehearsals WHERE template_id = ' . (int) $tpl['id'])->fetchColumn());

        ScheduleAdminHandler::handleCallback(
            $bot, $deps->texts, $deps->config, $access, $deps->templates, $deps->rehearsals, $deps->flows,
            $deps->generator, $deps->broadcast, $deps->presenter, $deps->settings, $deps->users, $deps->interactiveMenus,
            'sch:adm:be', self::ADMIN_TG,
        );
        self::assertStringContainsString('26.12.2026 19:00-21:00 | зал', $this->joinedBodies($bot));
        ScheduleAdminHandler::handleFlowMessage(
            $bot, $deps->texts, $deps->config, $deps->rehearsals, $deps->templates, $deps->flows,
            $deps->generator, $deps->broadcast, $deps->settings, self::ADMIN_TG,
            "26.12.2026 19:30 | Новый зал\n12.01.2027 18:00-19:30 | Камерный",
            null, $access, $deps->users, $deps->interactiveMenus,
        );
        self::assertStringContainsString('→', $this->joinedBodies($bot));
        ScheduleAdminHandler::handleCallback(
            $bot, $deps->texts, $deps->config, $access, $deps->templates, $deps->rehearsals, $deps->flows,
            $deps->generator, $deps->broadcast, $deps->presenter, $deps->settings, $deps->users, $deps->interactiveMenus,
            'sch:adm:be:ok', self::ADMIN_TG,
        );
        $edited = $deps->rehearsals->findById($keep);
        self::assertNotNull($edited);
        self::assertSame('2026-12-26 19:30:00', $edited['starts_at']);
        self::assertSame('Новый зал', $edited['address']);
        self::assertNull($edited['template_id']);
        $created = $deps->rehearsals->listStartingBetween('2027-01-12 00:00:00', '2027-01-13 00:00:00');
        self::assertCount(1, $created);
    }

    public function testAdminChatScheduleCommandAndTextFlow(): void
    {
        $config = $this->config();
        $pdo = Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        (new BotSettingsRepository($pdo))->set('admin_chat_id', (string) self::ADMIN_CHAT_ID);
        $users = new UserRepository($pdo);
        $users->create(self::ADMIN_TG, 'Админ', 'tenor', UserRole::ADMIN, UserStatus::ACTIVE);
        $users->create(self::MEMBER_TG, 'Участник', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');

        $bot = Nutgram::fake();
        $user = new User();
        $user->id = self::ADMIN_TG;
        $user->is_bot = false;
        $user->first_name = 'Админ';
        $bot->setCommonUser($user);
        $chat = new Chat();
        $chat->id = self::ADMIN_CHAT_ID;
        $chat->type = ChatType::SUPERGROUP;
        $bot->setCommonChat($chat);
        HandlerRegistry::register($bot, $texts, $config, $pdo);

        $bot->hearText('/schedule')->reply()->assertCalled('sendMessage');
        self::assertStringContainsString('Управление расписанием', $this->joinedBodies($bot));

        $open = (new UserOpenMenuRepository($pdo))->find(self::ADMIN_TG, self::ADMIN_CHAT_ID);
        self::assertNotNull($open);
        $this->hearAdminCallback($bot, 'sch:adm:vac', (int) $open['message_id']);

        $bot->hearText('05.01.2027 - 06.01.2027')->reply();
        self::assertStringContainsString('нет активных репетиций', $this->joinedBodies($bot));
    }

    private function hearAdminCallback(Nutgram $bot, string $data, int $messageId): void
    {
        $bot->hearUpdateType(\SergiX44\Nutgram\Telegram\Properties\UpdateType::CALLBACK_QUERY, [
            'id' => '1',
            'data' => $data,
            'from' => ['id' => self::ADMIN_TG, 'is_bot' => false, 'first_name' => 'T'],
            'message' => [
                'message_id' => $messageId,
                'date' => 1_703_892_479,
                'chat' => ['id' => self::ADMIN_CHAT_ID, 'type' => ChatType::SUPERGROUP->value],
            ],
        ]);
        $mode = $bot->getContainer()->get(\SergiX44\Nutgram\RunningMode\RunningMode::class);
        $modeRef = new \ReflectionObject($mode);
        $updateProp = $modeRef->getProperty('update');
        $updateProp->setAccessible(true);
        $update = $updateProp->getValue($mode);
        self::assertInstanceOf(\SergiX44\Nutgram\Telegram\Types\Common\Update::class, $update);
        $botRef = new \ReflectionObject($bot);
        $botUpdate = $botRef->getProperty('update');
        $botUpdate->setAccessible(true);
        $botUpdate->setValue($bot, $update);
        $bot->reply();
    }

    /**
     * @return array{0: \PDO, 1: ScheduleDeps, 2: Config}
     */
    private function boot(): array
    {
        $config = $this->config();
        $pdo = Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $users->create(self::ADMIN_TG, 'Админ', 'tenor', UserRole::ADMIN, UserStatus::ACTIVE);
        $users->create(self::MEMBER_TG, 'Участник', 'bass', UserRole::MEMBER, UserStatus::ACTIVE);
        $templates = new ScheduleTemplateRepository($pdo);
        $rehearsals = new RehearsalRepository($pdo);
        $flows = new UserFlowRepository($pdo);
        $settings = new BotSettingsRepository($pdo);
        $deps = new ScheduleDeps(
            $config,
            $templates,
            $rehearsals,
            $flows,
            $settings,
            new ScheduleGenerator($templates, $rehearsals, $settings),
            new SchedulePresenter($rehearsals, $texts),
            new ScheduleBroadcastService($users, $texts),
            $users,
            $texts,
            new InteractiveMenuService(new UserOpenMenuRepository($pdo)),
        );

        return [$pdo, $deps, $config];
    }

    private function joinedBodies(Nutgram $bot): string
    {
        $out = '';
        foreach ($bot->getRequestHistory() as $entry) {
            $out .= (string) $entry['request']->getBody() . "\n";
        }

        return $out;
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
            fakeNow: '2026-12-25T12:00:00+05:00',
        );
    }
}
