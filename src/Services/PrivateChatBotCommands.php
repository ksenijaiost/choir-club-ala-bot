<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\UserRepository;
use App\Text\TextRepository;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Command\BotCommand;
use SergiX44\Nutgram\Telegram\Types\Command\BotCommandScopeAllPrivateChats;
use SergiX44\Nutgram\Telegram\Types\Command\BotCommandScopeChat;

final class PrivateChatBotCommands
{
    public static function register(Nutgram $bot, TextRepository $texts, ?UserRepository $users = null): void
    {
        $memberCommands = self::memberCommands($texts);

        $scope = new BotCommandScopeAllPrivateChats();
        $bot->setMyCommands($memberCommands, $scope);
        $bot->setMyCommands($memberCommands, $scope, 'ru');

        if ($users === null) {
            return;
        }

        $staffCommands = self::staffCommands($texts);
        foreach ($users->listStaffTelegramIdsForBotCommands() as $telegramId) {
            $staffScope = BotCommandScopeChat::make(chat_id: $telegramId);
            $bot->setMyCommands($staffCommands, $staffScope);
            $bot->setMyCommands($staffCommands, $staffScope, 'ru');
        }
    }

    /**
     * @return list<BotCommand>
     */
    private static function memberCommands(TextRepository $texts): array
    {
        return [
            BotCommand::make($texts->get('commands.start'), $texts->get('commands.desc_start')),
            BotCommand::make($texts->get('commands.help'), $texts->get('commands.desc_help')),
            BotCommand::make($texts->get('commands.song'), $texts->get('commands.desc_song')),
            BotCommand::make($texts->get('commands.recordings'), $texts->get('commands.desc_recordings')),
            BotCommand::make($texts->get('commands.profile'), $texts->get('commands.desc_profile')),
            BotCommand::make($texts->get('commands.about'), $texts->get('commands.desc_about')),
            BotCommand::make($texts->get('commands.programs'), $texts->get('commands.desc_programs')),
            BotCommand::make($texts->get('commands.programs_edit'), $texts->get('commands.desc_programs_edit')),
            BotCommand::make($texts->get('commands.intro'), $texts->get('commands.desc_intro')),
            BotCommand::make($texts->get('commands.choir'), $texts->get('commands.desc_choir')),
        ];
    }

    /**
     * @return list<BotCommand>
     */
    private static function staffCommands(TextRepository $texts): array
    {
        $commands = self::memberCommands($texts);
        $commands[] = BotCommand::make($texts->get('commands.lists'), $texts->get('commands.desc_lists'));
        $commands[] = BotCommand::make($texts->get('commands.choirinfo'), $texts->get('commands.desc_choirinfo'));

        return $commands;
    }
}