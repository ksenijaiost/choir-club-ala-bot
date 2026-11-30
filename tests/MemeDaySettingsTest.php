<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\MemeSituation;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Handlers\MemeDeps;
use App\Handlers\MemeDaySettingsAdminHandler;
use App\Handlers\MemesChatHandler;
use App\Repositories\BotSettingsRepository;
use App\Repositories\MemeRepository;
use App\Repositories\UserDailyMemeRepository;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserOpenMenuRepository;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Services\DailyMemeService;
use App\Services\MemeDaySettingsService;
use App\Services\MemeService;
use App\Telegram\InteractiveMenuService;
use App\Text\TextRepository;
use App\Tests\Support\RecordingMemeMediaOutbound;
use App\Tests\Support\RecordingTelegramOutbound;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Telegram\Types\Media\PhotoSize;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

final class MemeDaySettingsTest extends TestCase
{
    private const MEMES_CHAT = -100_888_001;

    public function testDisabledByDefault(): void
    {
        $bundle = $this->bundle();
        $texts = $bundle['texts'];
        self::assertFalse($bundle['settings']->isEnabled());
        self::assertSame($texts->get('daily_meme.disabled_default'), $bundle['settings']->getDisabledText());

        $uid = $bundle['users']->create(801, 'Уч', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        self::assertSame('disabled', $bundle['daily']->deliver(801, $uid));
        self::assertNull($bundle['dailyRepo']->find($uid, $this->today()));
    }

    public function testEnableDisable(): void
    {
        $bundle = $this->bundle();
        $bundle['settings']->setEnabled(true);
        self::assertTrue($bundle['settings']->isEnabled());
        $bundle['settings']->setEnabled(false);
        self::assertFalse($bundle['settings']->isEnabled());
    }

    public function testChangeAndResetDisabledText(): void
    {
        $bundle = $this->bundle();
        $custom = 'Учим партии, мемы потом';
        $bundle['settings']->setDisabledText($custom);
        self::assertSame($custom, $bundle['settings']->getDisabledText());
        $bundle['settings']->resetDisabledText();
        self::assertSame($bundle['texts']->get('daily_meme.disabled_default'), $bundle['settings']->getDisabledText());
    }

    public function testDisabledTextValidationInFlow(): void
    {
        $bundle = $this->bundle();
        $bundle['flows']->set(1, 'meme_day_settings_edit', ['step' => 'typing']);
        $before = $bundle['settings']->getDisabledText();
        $bot = \SergiX44\Nutgram\Nutgram::fake();
        self::assertTrue(MemeDaySettingsAdminHandler::handleFlowMessage($bot, $bundle['deps'], 1, ''));
        self::assertSame($before, $bundle['settings']->getDisabledText());
        $bundle['flows']->set(1, 'meme_day_settings_edit', ['step' => 'typing']);
        self::assertTrue(MemeDaySettingsAdminHandler::handleFlowMessage(
            $bot,
            $bundle['deps'],
            1,
            str_repeat('x', MemeDaySettingsService::MAX_DISABLED_TEXT_LENGTH + 1),
        ));
        self::assertSame($before, $bundle['settings']->getDisabledText());
        $bundle['flows']->set(1, 'meme_day_settings_edit', ['step' => 'typing']);
        self::assertTrue(MemeDaySettingsAdminHandler::handleFlowMessage($bot, $bundle['deps'], 1, 'Нормальный текст'));
        self::assertSame('Нормальный текст', $bundle['settings']->getDisabledText());
    }

    public function testCommandForbiddenForNonOwner(): void
    {
        $bundle = $this->bundle();
        $bundle['users']->create(802, 'Админ', 'tenor', UserRole::ADMIN, UserStatus::ACTIVE);
        $access = new AccessControl($bundle['config']);
        $admin = $bundle['users']->findByTelegramId(802);
        self::assertNotNull($admin);
        self::assertFalse($access->isOwner($admin));
    }

    public function testOwnerAccessInPrivateAndMemesChat(): void
    {
        $bundle = $this->bundle();
        $bundle['users']->create(1, 'Owner', 'tenor', UserRole::OWNER, UserStatus::ACTIVE);
        $access = new AccessControl($bundle['config']);
        $owner = $bundle['users']->findByTelegramId(1);
        self::assertTrue($access->isOwner($owner));
        $config = $this->testConfig(memesChat: (string) self::MEMES_CHAT);
        $accessMemes = new AccessControl($config);
        self::assertTrue($accessMemes->isMemesChatId(self::MEMES_CHAT));
    }

    public function testMemesChatStillSavesWhenDisabled(): void
    {
        $bundle = $this->bundle();
        self::assertFalse($bundle['settings']->isEnabled());
        $photo = new Message();
        $large = new PhotoSize();
        $large->file_id = 'p';
        $large->file_unique_id = 'pu';
        $photo->photo = [$large];
        self::assertTrue(MemesChatHandler::saveDailyMediaIfNew($bundle['deps'], $photo, null));
        self::assertCount(1, $bundle['repo']->listBySituation(MemeSituation::DAILY));
    }

    public function testDeliverWhenEnabledWritesDailyAssignment(): void
    {
        $bundle = $this->bundle();
        $bundle['repo']->createDailyIfNew('m', 'mu', 'photo', null);
        $bundle['settings']->setEnabled(true);
        $uid = $bundle['users']->create(803, 'М', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        self::assertSame('sent', $bundle['daily']->deliver(803, $uid));
        self::assertNotNull($bundle['dailyRepo']->find($uid, $this->today()));
    }

    /**
     * @return array<string, mixed>
     */
    private function bundle(): array
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $config = $this->testConfig();
        $settingsRepo = new BotSettingsRepository($pdo);
        $settings = new MemeDaySettingsService($settingsRepo, $texts);
        $repo = new MemeRepository($pdo);
        $dailyRepo = new UserDailyMemeRepository($pdo);
        $users = new UserRepository($pdo);
        $flows = new UserFlowRepository($pdo);
        $media = new RecordingMemeMediaOutbound();
        $daily = new DailyMemeService($config, $repo, $dailyRepo, $media, $texts, $settings);
        $deps = new MemeDeps(
            $config,
            $users,
            $flows,
            $repo,
            $texts,
            new InteractiveMenuService(new UserOpenMenuRepository($pdo)),
            new MemeService($repo, $media, new RecordingTelegramOutbound()),
            $daily,
            $settings,
        );

        return [
            'pdo' => $pdo,
            'texts' => $texts,
            'config' => $config,
            'settings' => $settings,
            'settingsRepo' => $settingsRepo,
            'repo' => $repo,
            'dailyRepo' => $dailyRepo,
            'daily' => $daily,
            'deps' => $deps,
            'users' => $users,
            'flows' => $flows,
        ];
    }

    private function today(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Almaty')))->format('Y-m-d');
    }

    private function testConfig(string $memesChat = ''): Config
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
            memesChatId: $memesChat,
        );
    }
}