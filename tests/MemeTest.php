<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\MemeSituation;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Handlers\MemeAdminHandler;
use App\Handlers\MemeDeps;
use App\Jobs\PaymentReminderFirstJob;
use App\Repositories\BotSettingsRepository;
use App\Repositories\JobDeliveryRepository;
use App\Repositories\MemeRepository;
use App\Repositories\PaymentRecordRepository;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserOpenMenuRepository;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Services\AdminChatResolver;
use App\Services\AttendanceDiscipline;
use App\Services\AttendanceStreakService;
use App\Services\MemberBlockService;
use App\Services\DailyMemeService;
use App\Services\MemeDaySettingsService;
use App\Services\MemeService;
use App\Repositories\UserDailyMemeRepository;
use App\Services\NotificationRecipientResolver;
use App\Services\PaymentReminderTextService;
use App\Services\PaymentTexts;
use App\Repositories\BlockEventRepository;
use App\Repositories\AttendanceMarkRepository;
use App\Repositories\UserStreakAwardRepository;
use App\Telegram\InteractiveMenuService;
use App\Text\TextRepository;
use App\Tests\Support\RecordingMemeMediaOutbound;
use App\Tests\Support\RecordingTelegramOutbound;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Media\Animation;
use SergiX44\Nutgram\Telegram\Types\Media\PhotoSize;
use SergiX44\Nutgram\Telegram\Types\Message\Message;
final class MemeTest extends TestCase
{
    public function testUploadPhotoAndAnimation(): void
    {
        [$pdo, $deps, $bot, $admin] = $this->memeAdminFixture();
        MemeAdminHandler::openHome($bot, $deps, $admin);

        $deps->flows->set(9001, MemeDeps::FLOW_UPLOAD, ['situation' => MemeSituation::THIRD_STRIKE]);
        $message = $this->photoMessage('p_big', 'pu_big');
        MemeAdminHandler::handleMediaMessage($bot, $deps, $admin, $message, 9001);
        $rows = $deps->memes->listBySituation(MemeSituation::THIRD_STRIKE);
        self::assertCount(1, $rows);
        self::assertSame('photo', $rows[0]['media_type']);
        self::assertSame('p_big', $rows[0]['file_id']);

        $message = $this->animationMessage('a1', 'au1');
        MemeAdminHandler::handleMediaMessage($bot, $deps, $admin, $message, 9001);
        self::assertCount(2, $deps->memes->listBySituation(MemeSituation::THIRD_STRIKE));
    }

    public function testRejectsOtherMediaType(): void
    {
        [, $deps, $bot, $admin] = $this->memeAdminFixture();
        $deps->flows->set(9001, MemeDeps::FLOW_UPLOAD, ['situation' => MemeSituation::THIRD_STRIKE]);
        $message = new Message();
        $message->document = new \SergiX44\Nutgram\Telegram\Types\Media\Document();
        $message->document->file_id = 'doc';
        $message->document->file_unique_id = 'du';

        MemeAdminHandler::handleMediaMessage($bot, $deps, $admin, $message, 9001);
        self::assertSame([], $deps->memes->listBySituation(MemeSituation::THIRD_STRIKE));
    }

    public function testRandomPick(): void
    {
        $pdo = $this->pdo();
        $repo = new MemeRepository($pdo);
        $repo->create(MemeSituation::THIRD_STRIKE, 'a', 'au', 'photo', null);
        $repo->create(MemeSituation::THIRD_STRIKE, 'b', 'bu', 'photo', null);

        $seen = [];
        for ($i = 0; $i < 30; $i++) {
            $row = $repo->pickRandom(MemeSituation::THIRD_STRIKE);
            self::assertNotNull($row);
            $seen[(string) $row['file_id']] = true;
        }
        self::assertCount(2, $seen);
    }

    public function testFallbackWithoutMemes(): void
    {
        $texts = $this->texts();
        $outbound = new RecordingTelegramOutbound();
        $media = new RecordingMemeMediaOutbound();
        $service = new MemeService(new MemeRepository($this->pdo()), $media, $outbound);

        $service->sendWithText(42, MemeSituation::THIRD_STRIKE, 'plain');
        self::assertCount(1, $outbound->messages);
        self::assertSame('plain', $outbound->messages[0]['text']);
        self::assertSame([], $media->sends);
    }

    public function testFallbackOnTelegramError(): void
    {
        $pdo = $this->pdo();
        $repo = new MemeRepository($pdo);
        $repo->create(MemeSituation::THIRD_STRIKE, 'bad', 'bu', 'photo', null);
        $outbound = new RecordingTelegramOutbound();
        $media = new RecordingMemeMediaOutbound();
        $media->failNext = true;
        $service = new MemeService($repo, $media, $outbound);

        $service->sendWithText(55, MemeSituation::THIRD_STRIKE, 'fallback text');
        self::assertCount(1, $outbound->messages);
        self::assertSame('fallback text', $outbound->messages[0]['text']);
    }

    public function testLongCaptionSplitsMessages(): void
    {
        $pdo = $this->pdo();
        $repo = new MemeRepository($pdo);
        $repo->create(MemeSituation::PAYMENT_REMINDER, 'p', 'pu', 'photo', null);
        $outbound = new RecordingTelegramOutbound();
        $media = new RecordingMemeMediaOutbound();
        $service = new MemeService($repo, $media, $outbound);
        $long = str_repeat('а', 1030);

        $service->sendWithText(99, MemeSituation::PAYMENT_REMINDER, $long);
        self::assertCount(1, $media->sends);
        self::assertNull($media->sends[0]['caption']);
        self::assertCount(1, $outbound->messages);
        self::assertSame($long, $outbound->messages[0]['text']);
    }

    public function testDeleteMeme(): void
    {
        $pdo = $this->pdo();
        $repo = new MemeRepository($pdo);
        $id = $repo->create(MemeSituation::EXPELLED, 'x', 'xu', 'photo', null);
        self::assertTrue($repo->deleteById($id));
        self::assertNull($repo->findById($id));
    }

    public function testAdminOnlyAccess(): void
    {
        $texts = $this->texts();
        $config = $this->testConfig();
        $access = new AccessControl($config, new AdminChatResolver(new BotSettingsRepository($this->pdo()), $config));
        $member = ['role' => UserRole::MEMBER, 'status' => UserStatus::ACTIVE];
        $admin = ['role' => UserRole::ADMIN, 'status' => UserStatus::ACTIVE];

        self::assertFalse($access->canManageBroadcasts($member));
        self::assertTrue($access->canManageBroadcasts($admin));
    }

    public function testThirdStrikeTextAndMeme(): void
    {
        $texts = $this->texts();
        self::assertSame(
            '3 пропуска подряд без причины? Надима не рада!',
            $texts->get('discipline.third_strike'),
        );

        $pdo = $this->pdo();
        $users = new UserRepository($pdo);
        $uid = $users->create(801, 'Третий', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $users->setConsecutiveUnexcused($uid, 2);
        $member = $users->findByTelegramId(801);
        self::assertNotNull($member);

        $outbound = new RecordingTelegramOutbound();
        $media = new RecordingMemeMediaOutbound();
        $repo = new MemeRepository($pdo);
        $repo->create(MemeSituation::THIRD_STRIKE, 'm3', 'mu3', 'photo', null);
        $memes = new MemeService($repo, $media, $outbound);

        $config = $this->testConfig();
        $discipline = new AttendanceDiscipline(
            $users,
            $texts,
            new NotificationRecipientResolver($config, $users),
            $outbound,
            new MemberBlockService($users, new BlockEventRepository($pdo)),
            $memes,
        );

        $discipline->onUnexcusedRecorded($member, null);

        self::assertCount(1, $media->sends);
        self::assertStringContainsString('Надима не рада', (string) $media->sends[0]['caption']);
    }

    public function testPaymentReminderKeepsKeyboard(): void
    {
        putenv('FAKE_NOW=2026-04-15T12:10:00+05:00');

        $pdo = $this->pdo();
        $texts = $this->texts();
        $config = $this->testConfig();
        $users = new UserRepository($pdo);
        $users->create(901, 'Плательщик', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);

        $outbound = new RecordingTelegramOutbound();
        $media = new RecordingMemeMediaOutbound();
        (new MemeRepository($pdo))->create(MemeSituation::PAYMENT_REMINDER, 'pay', 'pu', 'photo', null);

        $settings = new BotSettingsRepository($pdo);
        $job = new PaymentReminderFirstJob(
            $users,
            new PaymentRecordRepository($pdo),
            $settings,
            new JobDeliveryRepository($pdo),
            $texts,
            new PaymentReminderTextService($settings, $texts, new PaymentTexts($texts)),
            $outbound,
            new MemeService(new MemeRepository($pdo), $media, $outbound),
        );

        $result = $job->runIfDue($config);
        self::assertSame(1, $result['sent']);
        self::assertCount(1, $media->sends);
        self::assertTrue($media->sends[0]['has_keyboard']);

        putenv('FAKE_NOW');
    }

    public function testStreakBrokenAndMilestoneUseMemes(): void
    {
        $texts = $this->texts();
        $config = $this->testConfig();
        $pdo = $this->pdo();
        $users = new UserRepository($pdo);
        $users->create(811, 'Серия', 'tenor', UserRole::MEMBER, UserStatus::ACTIVE);
        $member = $users->findByTelegramId(811);
        self::assertNotNull($member);

        $repo = new MemeRepository($pdo);
        $repo->create(MemeSituation::STREAK_BROKEN, 'sb', 'sbu', 'photo', null);
        $repo->create(MemeSituation::STREAK_MILESTONE, 'sm', 'smu', 'animation', null);

        $outbound = new RecordingTelegramOutbound();
        $media = new RecordingMemeMediaOutbound();
        $memes = new MemeService($repo, $media, $outbound);

        $users->setAttendanceStreak((int) $member['id'], 2, 2);
        $member = $users->findByTelegramId(811);
        self::assertNotNull($member);

        $streak = new AttendanceStreakService(
            new AttendanceMarkRepository($pdo),
            $users,
            new UserStreakAwardRepository($pdo),
            $texts,
            new NotificationRecipientResolver($config, $users),
            $outbound,
            $memes,
        );
        $result = $streak->onUnexcused($member);
        self::assertSame(MemeSituation::STREAK_BROKEN, $result->appendMemeSituation);

        $memes->sendWithText(811, MemeSituation::STREAK_BROKEN, (string) $result->appendLine);
        self::assertCount(1, $media->sends);

        $users->setAttendanceStreak((int) $member['id'], 3, 3);
        $member = $users->findByTelegramId(811);
        self::assertNotNull($member);
        $streak->onAttended($member);
        self::assertCount(2, $media->sends);
        self::assertSame('animation', $media->sends[1]['kind']);
    }

    /**
     * @return array{0: \PDO, 1: MemeDeps, 2: Nutgram, 3: array<string, mixed>}
     */
    private function memeAdminFixture(): array
    {
        $pdo = $this->pdo();
        $texts = $this->texts();
        $config = $this->testConfig();
        $users = new UserRepository($pdo);
        $users->create(9001, 'Админ', 'tenor', UserRole::ADMIN, UserStatus::ACTIVE);
        $admin = $users->findByTelegramId(9001);
        self::assertNotNull($admin);

        $flows = new UserFlowRepository($pdo);
        $repo = new MemeRepository($pdo);
        $outbound = new RecordingTelegramOutbound();
        $media = new RecordingMemeMediaOutbound();
        $service = new MemeService($repo, $media, $outbound);
        $memeDaySettings = new MemeDaySettingsService(new BotSettingsRepository($pdo), $texts);
        $daily = new DailyMemeService($config, $repo, new UserDailyMemeRepository($pdo), $media, $texts, $memeDaySettings);
        $deps = new MemeDeps($config, $users, $flows, $repo, $texts, new InteractiveMenuService(new UserOpenMenuRepository($pdo)), $service, $daily, $memeDaySettings);
        $bot = Nutgram::fake();

        return [$pdo, $deps, $bot, $admin];
    }

    private function photoMessage(string $fileId, string $uniqueId): Message
    {
        $small = new PhotoSize();
        $small->file_id = 'p_small';
        $small->file_unique_id = 'pu_small';
        $large = new PhotoSize();
        $large->file_id = $fileId;
        $large->file_unique_id = $uniqueId;
        $message = new Message();
        $message->photo = [$small, $large];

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

    private function pdo(): \PDO
    {
        $pdo = Connection::make($this->testConfig());
        (new Migrator($pdo, 'sqlite'))->migrate();

        return $pdo;
    }

    private function texts(): TextRepository
    {
        return TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
    }

    private function testConfig(): Config
    {
        return new Config(
            botToken: 'test-token',
            ownerTelegramId: '2',
            conductorTelegramId: '1',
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
            fakeNow: getenv('FAKE_NOW') !== false ? (string) getenv('FAKE_NOW') : null,
            botUsername: 'test_bot',
            memesChatId: '',
        );
    }
}