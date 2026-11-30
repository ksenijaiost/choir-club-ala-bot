<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Telegram\MemeMediaExtractor;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

final class MemesChatHandler
{
    public static function register(
        Nutgram $bot,
        MemeDeps $deps,
        AccessControl $access,
        UserRepository $users,
    ): void {
        $bot->onMessage(function (Nutgram $bot) use ($deps, $access, $users): void {
            $chat = $bot->chat();
            if ($chat === null || !$access->isMemesChatId((int) $chat->id)) {
                return;
            }

            $message = $bot->message();
            if ($message === null) {
                return;
            }

            $text = trim($message->text ?? '');
            if (str_starts_with($text, '/delmeme')) {
                self::handleDelMeme($bot, $deps, $access, $users, $message);

                return;
            }

            $telegramId = $bot->userId();
            $createdBy = null;
            if ($telegramId !== null) {
                $row = $users->findByTelegramId($telegramId);
                if ($row !== null) {
                    $createdBy = (int) $row['id'];
                }
            }

            if (self::saveDailyMediaIfNew($deps, $message, $createdBy)) {
                self::tryThumbsUp($bot, (int) $chat->id, (int) $message->message_id);
            }
        });
    }

    public static function saveDailyMediaIfNew(MemeDeps $deps, Message $message, ?int $createdByUserId): bool
    {
        $media = MemeMediaExtractor::fromMessage($message);
        if ($media === null) {
            return false;
        }

        return $deps->memes->createDailyIfNew(
            $media['file_id'],
            $media['file_unique_id'],
            $media['media_type'],
            $createdByUserId,
        ) !== null;
    }

    private static function handleDelMeme(
        Nutgram $bot,
        MemeDeps $deps,
        AccessControl $access,
        UserRepository $users,
        Message $message,
    ): void {
        $telegramId = $bot->userId();
        if ($telegramId === null) {
            return;
        }

        $actor = $users->findByTelegramId($telegramId);
        $chatId = (int) ($bot->chatId() ?? 0);

        if ($actor === null || !$access->canManageDailyMemePool($actor)) {
            $bot->sendMessage(chat_id: $chatId, text: $deps->texts->get('daily_meme.del_forbidden'));

            return;
        }

        $target = $message->reply_to_message;
        if ($target === null) {
            $bot->sendMessage(chat_id: $chatId, text: $deps->texts->get('daily_meme.del_no_reply'));

            return;
        }

        $media = MemeMediaExtractor::fromMessage($target);
        if ($media === null) {
            $bot->sendMessage(chat_id: $chatId, text: $deps->texts->get('daily_meme.del_no_media'));

            return;
        }

        if (!$deps->memes->deleteByFileUniqueId($media['file_unique_id'])) {
            $bot->sendMessage(chat_id: $chatId, text: $deps->texts->get('daily_meme.del_not_found'));

            return;
        }

        $bot->sendMessage(chat_id: $chatId, text: $deps->texts->get('daily_meme.deleted'));
    }

    private static function tryThumbsUp(Nutgram $bot, int $chatId, int $messageId): void
    {
        try {
            $bot->setMessageReaction(
                chat_id: $chatId,
                message_id: $messageId,
                reaction: [['type' => 'emoji', 'emoji' => '👍']],
            );
        } catch (\Throwable) {
        }
    }
}