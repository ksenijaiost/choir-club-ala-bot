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
use App\Telegram\MemeMediaExtractor;
use App\Telegram\MenuKeyboard;
use App\Telegram\TelegramFileExtractor;
use App\Text\TextRepository;
use App\Tests\Support\RecordingMemeMediaOutbound;
use App\Tests\Support\RecordingTelegramOutbound;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Telegram\Types\Media\Animation;
use SergiX44\Nutgram\Telegram\Types\Media\Document;
use SergiX44\Nutgram\Telegram\Types\Media\PhotoSize;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

final class DailyMemeTest extends TestCase
{
    public function testMemesChatSavesPhotoAndGif(): void
    {
        $deps = $this->deps();
        $photo = $this->photoMessage('p1', 'pu1');
        self::assertTrue(MemesChatHandler::saveDailyMediaIfNew($deps, $photo, null));

        $gif = $this->animationMessage('a1', 'au1');
        self::assertTrue(MemesChatHandler::saveDailyMediaIfNew($deps, $gif, null));
        self::assertCount(2, $deps->memes->listBySituation(MemeSituation::DAILY));
    }

    public function testDuplicateFileUniqueIdIgnored(): void
    {
        $deps = $this->deps();
        self::assertTrue(MemesChatHandler::saveDailyMediaIfNew($deps, $this->photoMessage('p1', 'dup'), null));
        self::assertFalse(MemesChatHandler::saveDailyMediaIfNew($deps, $this->photoMessage('p2', 'dup'), null));
        self::assertCount(1, $deps->memes->listBySituation(MemeSituation::DAILY));
    }

    public function testDelMemeAccess(): void
    {
        $access = new AccessControl($this->testConfig());
        $admin = ['role' => UserRole::ADMIN, 'status' => UserStatus::ACTIVE];
        $member = ['role' => UserRole::MEMBER, 'status' => UserStatus::ACTIVE];
        $owner = ['role' => UserRole::OWNER, 'status' => UserStatus::ACTIVE];
        $conductor = ['role' => UserRole::CONDUCTOR, 'status' => UserStatus::ACTIVE];

        self::assertTrue($access->canManageDailyMemePool($admin));
        self::assertTrue($access->canManageDailyMemePool($owner));
        self::assertFalse($access->canManageDailyMemePool($member));
        self::assertFalse($access->canManageDailyMemePool($conductor));
    }

    public function testDeleteByFileUniqueId(): void
    {
        $deps = $this->deps();
        MemesChatHandler::saveDailyMediaIfNew($deps, $this->photoMessage('p1', 'x'), null);
        self::assertTrue($deps->memes->deleteByFileUniqueId('x'));
        self::assertNull($deps->memes->findByFileUniqueId('x'));
    }

    public function testOnePerDaySharedLimit(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $repo = new MemeRepository($pdo);
        $repo->createDailyIfNew('p1', 'u1', 'photo', null);
        $repo->createDailyIfNew('p2', 'u2', 'photo', null);
        $users = new UserRepository($pdo);
        $uid = $users->create(601, 'Мемчик', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $media = new RecordingMemeMediaOutbound();
        $settings = new MemeDaySettingsService(new BotSettingsRepository($pdo), $texts);
        $settings->setEnabled(true);
        $service = new DailyMemeService(
            $this->testConfig(),
            $repo,
            new UserDailyMemeRepository($pdo),
            $media,
            $texts,
            $settings,
        );

        self::assertSame('sent', $service->deliver(601, $uid));
        $firstId = $media->sends[0]['file_id'];

        self::assertSame('sent', $service->deliver(601, $uid));
        self::assertSame($firstId, $media->sends[1]['file_id']);
        self::assertSame($texts->get('daily_meme.repeat_caption'), $media->sends[1]['caption']);
    }

    public function testReshuffleWhenMemeDeleted(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $repo = new MemeRepository($pdo);
        $id = $repo->createDailyIfNew('gone', 'gone_u', 'photo', null);
        $repo->createDailyIfNew('stay', 'stay_u', 'photo', null);
        $users = new UserRepository($pdo);
        $uid = $users->create(602, 'Два', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $daily = new UserDailyMemeRepository($pdo);
        $daily->upsert($uid, (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Almaty')))->format('Y-m-d'), $id);
        $repo->deleteById($id);

        $media = new RecordingMemeMediaOutbound();
        $settings = new MemeDaySettingsService(new BotSettingsRepository($pdo), $texts);
        $settings->setEnabled(true);
        $service = new DailyMemeService($this->testConfig(), $repo, $daily, $media, $texts, $settings);
        self::assertSame('sent', $service->deliver(602, $uid));
        self::assertSame('stay', $media->sends[0]['file_id']);
    }

    public function testEmptyPool(): void
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $users = new UserRepository($pdo);
        $uid = $users->create(603, 'Пусто', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $settings = new MemeDaySettingsService(new BotSettingsRepository($pdo), $texts);
        $settings->setEnabled(true);
        $service = new DailyMemeService(
            $this->testConfig(),
            new MemeRepository($pdo),
            new UserDailyMemeRepository($pdo),
            new RecordingMemeMediaOutbound(),
            $texts,
            $settings,
        );
        self::assertSame('empty', $service->deliver(603, $uid));
    }

    public function testGifInAdminChatNotTreatedAsRecording(): void
    {
        $message = new Message();
        $message->animation = new Animation();
        $message->animation->file_id = 'gif';
        $message->animation->file_unique_id = 'gif_u';
        $message->document = new Document();
        $message->document->file_id = 'doc';
        $message->document->file_unique_id = 'doc_u';

        self::assertNotNull(MemeMediaExtractor::fromMessage($message));
        self::assertNotNull(TelegramFileExtractor::fromMessage($message));
    }

    public function testDailyMemeButtonIsLastInMenu(): void
    {
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        foreach ([UserRole::MEMBER, UserRole::ADMIN, UserRole::CONDUCTOR, UserRole::OWNER] as $role) {
            $labels = MenuKeyboard::buttonLabelsForUser($texts, ['role' => $role]);
            self::assertSame($texts->get('menu.daily_meme'), $labels[array_key_last($labels)], $role);
        }
    }

    private function deps(): MemeDeps
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $config = $this->testConfig();
        $users = new UserRepository($pdo);
        $flows = new UserFlowRepository($pdo);
        $repo = new MemeRepository($pdo);
        $media = new RecordingMemeMediaOutbound();
        $settings = new MemeDaySettingsService(new BotSettingsRepository($pdo), $texts);

        return new MemeDeps(
            $config,
            $users,
            $flows,
            $repo,
            $texts,
            new InteractiveMenuService(new UserOpenMenuRepository($pdo)),
            new MemeService($repo, $media, new RecordingTelegramOutbound()),
            new DailyMemeService($config, $repo, new UserDailyMemeRepository($pdo), $media, $texts, $settings),
            $settings,
        );
    }

    private function photoMessage(string $fileId, string $uniqueId): Message
    {
        $large = new PhotoSize();
        $large->file_id = $fileId;
        $large->file_unique_id = $uniqueId;
        $message = new Message();
        $message->photo = [$large];

        return $message;
    }

    private function animationMessage(string $fileId, string $uniqueId): Message
    {
        $message = new Message();
        $message->animation = new Animation();
        $message->animation->file_id = $fileId;
        $message->animation->file_unique_id = $uniqueId;

        return $message;
    }

    private function testConfig(): Config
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
            memesChatId: '',
        );
    }
}