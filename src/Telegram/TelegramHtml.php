<?php

declare(strict_types=1);

namespace App\Telegram;

use SergiX44\Nutgram\Telegram\Types\Message\Message;
use SergiX44\Nutgram\Telegram\Types\Message\MessageEntity;
use SergiX44\Nutgram\Telegram\Types\User\User;

final class TelegramHtml
{
    public const ABOUT_MAX_VISIBLE_CHARS = 4000;

    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function plainText(string $htmlOrText): string
    {
        $decoded = html_entity_decode(strip_tags($htmlOrText), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim($decoded);
    }

    public static function visibleLength(string $htmlOrText): int
    {
        return mb_strlen(self::plainText($htmlOrText));
    }

    public static function stripPremiumEmojiTags(string $html): string
    {
        $stripped = preg_replace('/<tg-emoji\b[^>]*>(.*?)<\/tg-emoji>/isu', '$1', $html);

        return $stripped ?? $html;
    }

    public static function sanitizeUserHtml(?string $html, string $plainFallback): string
    {
        if ($html !== null && $html !== '') {
            return self::stripPremiumEmojiTags($html);
        }

        return self::escape($plainFallback);
    }

    public static function fromMessage(?Message $message): ?string
    {
        if ($message === null) {
            return null;
        }
        $text = $message->text ?? $message->caption ?? '';
        if ($text === '') {
            return null;
        }
        $entities = $message->entities ?? $message->caption_entities ?? [];
        if ($entities === [] || $entities === null) {
            return null;
        }

        /** @var list<MessageEntity> $entities */
        return self::fromEntities($text, $entities);
    }

    /**
     * @param list<MessageEntity> $entities
     */
    public static function fromEntities(string $text, array $entities): string
    {
        if ($entities === []) {
            return self::escape($text);
        }

        usort($entities, static function (MessageEntity $a, MessageEntity $b): int {
            $cmp = ($a->offset ?? 0) <=> ($b->offset ?? 0);
            if ($cmp !== 0) {
                return $cmp;
            }

            return ($b->length ?? 0) <=> ($a->length ?? 0);
        });

        $groups = [];
        foreach ($entities as $entity) {
            $key = ($entity->offset ?? 0) . ':' . ($entity->length ?? 0);
            $groups[$key][] = $entity;
        }

        $parts = [];
        $cursor = 0;
        $textLen = self::utf16Length($text);

        foreach ($groups as $group) {
            $first = $group[0];
            $offset = (int) ($first->offset ?? 0);
            $length = (int) ($first->length ?? 0);
            if ($offset < $cursor) {
                continue;
            }
            if ($offset > $cursor) {
                $parts[] = self::escape(self::utf16Substring($text, $cursor, $offset - $cursor));
            }

            $segment = self::utf16Substring($text, $offset, $length);
            $segment = self::escape($segment);
            foreach (array_reverse($group) as $entity) {
                $segment = self::wrapEntity($entity, $segment);
            }
            $parts[] = $segment;
            $cursor = $offset + $length;
        }

        if ($cursor < $textLen) {
            $parts[] = self::escape(self::utf16Substring($text, $cursor, $textLen - $cursor));
        }

        $html = implode('', $parts);

        return self::stripPremiumEmojiTags($html);
    }

    private static function wrapEntity(MessageEntity $entity, string $escapedInner): string
    {
        $rawType = $entity->type ?? '';
        $type = $rawType instanceof \SergiX44\Nutgram\Telegram\Properties\MessageEntityType
            ? $rawType->value
            : (string) $rawType;

        return match ($type) {
            'bold', 'strong' => '<b>' . $escapedInner . '</b>',
            'italic', 'emphasis' => '<i>' . $escapedInner . '</i>',
            'underline' => '<u>' . $escapedInner . '</u>',
            'strikethrough' => '<s>' . $escapedInner . '</s>',
            'spoiler' => '<span class="tg-spoiler">' . $escapedInner . '</span>',
            'code' => '<code>' . $escapedInner . '</code>',
            'pre' => '<pre>' . $escapedInner . '</pre>',
            'text_link' => '<a href="' . self::escapeAttribute((string) ($entity->url ?? '')) . '">' . $escapedInner . '</a>',
            'text_mention' => '<a href="tg://user?id=' . (int) ($entity->user?->id ?? 0) . '">' . $escapedInner . '</a>',
            'custom_emoji' => $escapedInner,
            default => $escapedInner,
        };
    }

    private static function escapeAttribute(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function utf16Length(string $text): int
    {
        return (int) (strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) / 2);
    }

    private static function utf16Substring(string $text, int $offset, int $length): string
    {
        if ($length <= 0) {
            return '';
        }
        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $slice = substr($utf16, $offset * 2, $length * 2);
        if ($slice === false || $slice === '') {
            return '';
        }

        return mb_convert_encoding($slice, 'UTF-8', 'UTF-16LE') ?: '';
    }

    public static function userLink(int $telegramId, string $label): string
    {
        return '<a href="tg://user?id=' . $telegramId . '">' . self::escape($label) . '</a>';
    }

    public static function usernameLink(string $username): string
    {
        $username = ltrim(trim($username), '@');
        if ($username === '') {
            return '';
        }

        return '<a href="https://t.me/' . self::escapeAttribute($username) . '">@' . self::escape($username) . '</a>';
    }

    /**
     * @return array{profile_line: string, telegram_id_line: string}
     */
    public static function profileBlock(string $profileLabel, string $idLabel, int $telegramId, string $linkLabel, ?string $username): array
    {
        $profile = self::escape($profileLabel) . self::userLink($telegramId, $linkLabel);
        $trimmedUsername = $username !== null ? trim($username) : '';
        if ($trimmedUsername !== '') {
            $profile .= ' (' . self::usernameLink($trimmedUsername) . ')';
        }

        return [
            'profile_line' => $profile,
            'telegram_id_line' => self::escape($idLabel) . (string) $telegramId,
        ];
    }

    public static function telegramDisplayName(?User $user): string
    {
        if ($user === null) {
            return '—';
        }

        $parts = array_filter([trim($user->first_name ?? ''), trim($user->last_name ?? '')]);

        return $parts !== [] ? implode(' ', $parts) : 'User';
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function memberNameLink(array $user): string
    {
        $telegramId = (int) ($user['telegram_id'] ?? 0);
        $label = (string) ($user['display_name'] ?? '');

        return $telegramId > 0 ? self::userLink($telegramId, $label) : self::escape($label);
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function memberUsernameSuffix(array $user): string
    {
        $username = trim((string) ($user['telegram_username'] ?? ''));
        if ($username === '') {
            return '';
        }

        return ' ' . self::usernameLink($username);
    }
}