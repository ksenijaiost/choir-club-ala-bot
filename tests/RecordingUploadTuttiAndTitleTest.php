<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config;
use App\Database\Connection;
use App\Database\Migrator;
use App\Domain\MaterialType;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Domain\VoicePart;
use App\Handlers\MaterialsCallbackHandler;
use App\Handlers\MaterialsFlowHandler;
use App\Repositories\MaterialRepository;
use App\Repositories\SongRepository;
use App\Repositories\UserFlowRepository;
use App\Repositories\UserOpenMenuRepository;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Tests\Support\MaterialsTestDeps;
use App\Telegram\InteractiveMenuService;
use App\Text\TextRepository;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\User\User;

final class RecordingUploadTuttiAndTitleTest extends TestCase
{
    private const ADMIN_CHAT_ID = -1008035505540528;
    private const ADMIN_TG = 88001;

    public function testPartPickerShowsSongTitleAndTuttiToggle(): void
    {
        $deps = $this->deps();
        $songId = $deps->songs->create('Реквием');
        $deps->flows->set(self::ADMIN_TG, 'material_upload', [
            'admin_chat_id' => self::ADMIN_CHAT_ID,
            'wizard_message_id' => 501,
            'song_id' => $songId,
            'type' => MaterialType::RECORDING,
            'step' => 'part',
            'selected_parts' => [],
            'file_id' => 'f',
            'file_unique_id' => 'uniq',
        ]);

        $bot = Nutgram::fake();
        $bot->setCommonUser($this->telegramUser(self::ADMIN_TG));
        MaterialsFlowHandler::sendRecordingPartPicker($bot, $deps, self::ADMIN_TG);

        $texts = [];
        $hasTutti = false;
        foreach ($bot->getRequestHistory() as $entry) {
            $body = (string) $entry['request']->getBody();
            $texts[] = $body;
            if (str_contains($body, 'mat:up:pt:all')) {
                $hasTutti = true;
            }
        }
        self::assertTrue($hasTutti);
        self::assertTrue(
            (bool) array_filter($texts, static fn (string $body): bool => str_contains($body, 'Реквием')),
        );

        $actor = $deps->users->findByTelegramId(self::ADMIN_TG);
        self::assertNotNull($actor);
        $access = new AccessControl($this->testConfig());

        MaterialsCallbackHandler::handle($bot, $deps, $access, $actor, 'mat:up:pt:all');
        self::assertSame(VoicePart::CODES, $deps->flows->get(self::ADMIN_TG)['context']['selected_parts'] ?? []);
        self::assertSame(
            '✅ ' . $deps->texts->get('admin_chat.recording_tutti'),
            $this->buttonTextForCallback($bot, 'mat:up:pt:all'),
        );

        MaterialsCallbackHandler::handle($bot, $deps, $access, $actor, 'mat:up:pt:all');
        self::assertSame([], $deps->flows->get(self::ADMIN_TG)['context']['selected_parts'] ?? []);
        self::assertSame(
            $deps->texts->get('admin_chat.recording_tutti'),
            $this->buttonTextForCallback($bot, 'mat:up:pt:all'),
        );
    }

    private function buttonTextForCallback(Nutgram $bot, string $callbackData): ?string
    {
        $last = null;
        foreach ($bot->getRequestHistory() as $entry) {
            $uri = (string) $entry['request']->getUri();
            if (!str_contains($uri, 'editMessageReplyMarkup') && !str_contains($uri, 'sendMessage') && !str_contains($uri, 'editMessageText')) {
                continue;
            }
            $body = json_decode((string) $entry['request']->getBody(), true);
            if (is_array($body)) {
                $last = $body;
            }
        }
        if (!is_array($last)) {
            return null;
        }
        $markup = $last['reply_markup'] ?? null;
        if (is_string($markup)) {
            $markup = json_decode($markup, true);
        }
        if (!is_array($markup)) {
            return null;
        }
        foreach ($markup['inline_keyboard'] ?? [] as $row) {
            foreach ($row as $button) {
                if (($button['callback_data'] ?? '') === $callbackData) {
                    return (string) ($button['text'] ?? '');
                }
            }
        }

        return null;
    }

    private function deps(): \App\Handlers\MaterialsDeps
    {
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $config = $this->testConfig();
        $pdo = Connection::make($config);
        (new Migrator($pdo, 'sqlite'))->migrate();
        $users = new UserRepository($pdo);
        $users->create(self::ADMIN_TG, 'Админ', 'tenor', UserRole::ADMIN, UserStatus::ACTIVE);

        return MaterialsTestDeps::build(
            $config,
            $pdo,
            $users,
            new UserFlowRepository($pdo),
            new SongRepository($pdo),
            new MaterialRepository($pdo),
            $texts,
            new InteractiveMenuService(new UserOpenMenuRepository($pdo)),
        );
    }

    private function telegramUser(int $id): User
    {
        $user = new User();
        $user->id = $id;
        $user->first_name = 'Админ';

        return $user;
    }

    private function testConfig(): Config
    {
        return new Config(
            botToken: 'test-token',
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
            webhookSecret: 'secret',
            adminPagesKey: 'admin-key',
            webhookUrl: '',
            fakeNow: null,
        );
    }
}
