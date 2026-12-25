<?php

declare(strict_types=1);

namespace App\Tests;

use App\Services\AdminChatBotCommands;
use App\Services\PrivateChatBotCommands;
use App\Text\TextRepository;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Nutgram;

final class BotCommandsRegistrationTest extends TestCase
{
    private const ADMIN_CHAT_ID = -1009001;

    public function testPrivateChatCommandsRegisteredForDefaultAndRussian(): void
    {
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $bot = Nutgram::fake();

        PrivateChatBotCommands::register($bot, $texts);

        $bot->assertCalled('setMyCommands', 2);
        self::assertSame([null, 'ru'], $this->languageCodesFromSetMyCommands($bot));

        $commandsJson = $this->firstSetMyCommandsPayload($bot)['commands'] ?? '[]';
        foreach (['start', 'help', 'song', 'recordings', 'profile', 'about', 'programs', 'programs_edit', 'intro', 'choir'] as $name) {
            self::assertStringContainsString('"command":"' . $name . '"', $commandsJson);
        }
        self::assertStringNotContainsString('"command":"stats"', $commandsJson);
    }

    public function testAdminChatCommandsRegisteredForDefaultAndRussian(): void
    {
        $texts = TextRepository::fromFile(dirname(__DIR__) . '/texts/ru.json');
        $bot = Nutgram::fake();

        AdminChatBotCommands::registerForAdminChat($bot, $texts, self::ADMIN_CHAT_ID);

        $bot->assertCalled('setMyCommands', 2);
        self::assertSame([null, 'ru'], $this->languageCodesFromSetMyCommands($bot));

        $commandsJson = $this->firstSetMyCommandsPayload($bot)['commands'] ?? '[]';
        foreach (['notes', 'songs', 'members', 'edit', 'programs_edit', 'rsvp', 'broadcast', 'polls', 'stats', 'lists', 'choirinfo', 'schedule'] as $name) {
            self::assertStringContainsString('"command":"' . $name . '"', $commandsJson);
        }
        self::assertStringNotContainsString('"command":"translit"', $commandsJson);

        $decoded = json_decode($commandsJson, true);
        self::assertIsArray($decoded);
        self::assertCount(12, $decoded);
    }

    /**
     * @return list<string|null>
     */
    private function languageCodesFromSetMyCommands(Nutgram $bot): array
    {
        $codes = [];
        foreach ($bot->getRequestHistory() as $entry) {
            if (!str_contains($entry['request']->getUri()->getPath(), 'setMyCommands')) {
                continue;
            }
            $data = json_decode((string) $entry['request']->getBody(), true);
            $codes[] = array_key_exists('language_code', $data)
                ? ($data['language_code'] !== '' ? $data['language_code'] : null)
                : null;
        }

        return $codes;
    }

    /**
     * @return array<string, mixed>
     */
    private function firstSetMyCommandsPayload(Nutgram $bot): array
    {
        foreach ($bot->getRequestHistory() as $entry) {
            if (str_contains($entry['request']->getUri()->getPath(), 'setMyCommands')) {
                return json_decode((string) $entry['request']->getBody(), true) ?: [];
            }
        }

        self::fail('setMyCommands was not called');

        return [];
    }
}