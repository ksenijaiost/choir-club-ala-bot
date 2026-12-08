<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\UserProfilePhotoRepository;
use App\Telegram\SafeTelegram;
use App\Telegram\TelegramHtml;
use App\Text\TextRepository;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Input\InputMediaPhoto;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class ProfileCardService
{
    private const CAPTION_LIMIT = 1024;

    public function __construct(
        private readonly TextRepository $texts,
        private readonly UserRolePresenter $roles,
        private readonly ProfileBirthdayFormatter $birthdays,
        private readonly UserProfilePhotoRepository $photos,
    ) {
    }

    /**
     * @param array<string, mixed> $subject
     * @param array<string, mixed>|null $viewer
     */
    public function buildHtml(array $subject, ?array $viewer, bool $viewerIsAdmin): string
    {
        $lines = [];
        $display = TelegramHtml::escape($this->roles->displayNameWithBadge($subject));
        $lines[] = '<b>' . $display . '</b>';

        $first = trim((string) ($subject['real_first_name'] ?? ''));
        $last = trim((string) ($subject['real_last_name'] ?? ''));
        if ($first !== '' || $last !== '') {
            $lines[] = TelegramHtml::escape(trim($first . ' ' . $last));
        }

        $partLabel = VoicePartRules::partLabelForDisplay($this->texts, $subject);
        if ($partLabel !== null && $partLabel !== '') {
            $lines[] = TelegramHtml::escape($this->texts->get('profile.card_part_line', ['part' => $partLabel]));
        }

        $showYear = $viewer !== null
            && (int) ($viewer['id'] ?? 0) === (int) ($subject['id'] ?? 0);
        $showYear = $showYear || $viewerIsAdmin;
        $birthday = $this->birthdays->formatForUser($subject, $showYear);
        if ($birthday !== '') {
            $lines[] = TelegramHtml::escape('🎂 ' . $birthday);
        }

        $telegramLine = $this->telegramLine($subject);
        if ($telegramLine !== '') {
            $lines[] = $telegramLine;
        }

        $about = trim((string) ($subject['about_text'] ?? ''));
        if ($about !== '') {
            if ($lines !== []) {
                $lines[] = '';
            }
            $lines[] = $about;
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $subject
     */
    public function sendCard(
        Nutgram $bot,
        int $chatId,
        array $subject,
        ?array $viewer,
        bool $viewerIsAdmin,
        ?InlineKeyboardMarkup $keyboard = null,
        ?string $prefixHtml = null,
    ): void {
        $html = $this->buildHtml($subject, $viewer, $viewerIsAdmin);
        if ($prefixHtml !== null && $prefixHtml !== '') {
            $html = $prefixHtml . "\n\n" . $html;
        }

        $photoIds = array_map(
            static fn (array $row): string => (string) $row['telegram_file_id'],
            $this->photos->listForUser((int) ($subject['id'] ?? 0)),
        );

        if ($photoIds === []) {
            SafeTelegram::sendMessage($bot, $html, $chatId, $keyboard, ParseMode::HTML, true);

            return;
        }

        if (count($photoIds) === 1) {
            if (mb_strlen($html) <= self::CAPTION_LIMIT) {
                SafeTelegram::call(static function () use ($bot, $chatId, $photoIds, $html): void {
                    $bot->sendPhoto(
                        photo: $photoIds[0],
                        chat_id: $chatId,
                        caption: $html,
                        parse_mode: ParseMode::HTML,
                    );
                });
                if ($keyboard !== null) {
                    SafeTelegram::sendMessage(
                        $bot,
                        $this->texts->get('profile.card_keyboard_anchor'),
                        $chatId,
                        $keyboard,
                        null,
                        true,
                    );
                }

                return;
            }

            SafeTelegram::call(static function () use ($bot, $chatId, $photoIds): void {
                $bot->sendPhoto(photo: $photoIds[0], chat_id: $chatId);
            });
            SafeTelegram::sendMessage($bot, $html, $chatId, $keyboard, ParseMode::HTML, true);

            return;
        }

        $media = [];
        foreach ($photoIds as $index => $fileId) {
            if ($index === 0 && mb_strlen($html) <= self::CAPTION_LIMIT) {
                $media[] = InputMediaPhoto::make(
                    media: $fileId,
                    caption: $html,
                    parse_mode: ParseMode::HTML,
                );
            } else {
                $media[] = InputMediaPhoto::make(media: $fileId);
            }
        }

        SafeTelegram::call(static function () use ($bot, $chatId, $media): void {
            $bot->sendMediaGroup(media: $media, chat_id: $chatId);
        });

        if (mb_strlen($html) > self::CAPTION_LIMIT) {
            SafeTelegram::sendMessage($bot, $html, $chatId, $keyboard, ParseMode::HTML, true);
        } elseif ($keyboard !== null) {
            SafeTelegram::sendMessage(
                $bot,
                $this->texts->get('profile.card_keyboard_anchor'),
                $chatId,
                $keyboard,
                null,
                true,
            );
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    private function telegramLine(array $user): string
    {
        $username = trim((string) ($user['telegram_username'] ?? ''));
        if ($username !== '') {
            return TelegramHtml::escape(
                $this->texts->get('profile.card_telegram_username', ['username' => '@' . $username]),
            );
        }

        $telegramId = (int) ($user['telegram_id'] ?? 0);
        if ($telegramId <= 0) {
            return '';
        }

        $label = TelegramHtml::escape($this->texts->get('profile.card_telegram_write'));
        $url = 'tg://user?id=' . $telegramId;

        return $this->texts->get('profile.card_telegram_link', [
            'link' => '<a href="' . TelegramHtml::escape($url) . '">' . $label . '</a>',
        ]);
    }
}