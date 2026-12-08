<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;
use App\Repositories\UserProfilePhotoRepository;
use App\Support\ErrorLog;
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
        private readonly Config $config,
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
    public function buildHeaderHtml(array $subject, ?array $viewer, bool $viewerIsAdmin, bool $hideTelegramLine = false): string
    {
        $lines = [];
        $display = TelegramHtml::escape($this->roles->displayNameWithBadge($subject));
        $lines[] = '<b>' . $display . '</b>';

        $first = trim((string) ($subject['real_first_name'] ?? ''));
        $last = trim((string) ($subject['real_last_name'] ?? ''));
        if ($first !== '' || $last !== '') {
            $lines[] = TelegramHtml::escape(trim($first . ' ' . $last));
        }

        if (VoicePartRules::isConductor($subject)) {
            $lines[] = TelegramHtml::escape($this->texts->get('profile.card_conductor_line'));
        } else {
            $partLabel = VoicePartRules::partLabelForDisplay($this->texts, $subject);
            if ($partLabel !== null && $partLabel !== '') {
                $lines[] = TelegramHtml::escape($this->texts->get('profile.card_part_line', ['part' => $partLabel]));
            }
        }

        $showYear = $viewer !== null
            && (int) ($viewer['id'] ?? 0) === (int) ($subject['id'] ?? 0);
        $showYear = $showYear || $viewerIsAdmin;
        $birthday = $this->birthdays->formatForUser($subject, $showYear);
        if ($birthday !== '') {
            $lines[] = TelegramHtml::escape('🎂 ' . $birthday);
        }

        if (!$hideTelegramLine) {
            $telegramLine = $this->telegramLine($subject);
            if ($telegramLine !== '') {
                $lines[] = $telegramLine;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $subject
     * @param array<string, mixed>|null $viewer
     */
    public function buildHtml(array $subject, ?array $viewer, bool $viewerIsAdmin): string
    {
        $header = $this->buildHeaderHtml($subject, $viewer, $viewerIsAdmin);
        $about = trim((string) ($subject['about_text'] ?? ''));
        if ($about === '') {
            return $header;
        }

        return $header . "\n\n" . $about;
    }

    /**
     * @param array<string, mixed> $subject
     */
    /**
     * Карточка для раздела «Наш хор»: без ника/ссылки, без года (кроме своей), без админ-режима.
     *
     * @param array<string, mixed> $subject
     * @param array<string, mixed>|null $viewer
     */
    public function sendPeerCard(
        Nutgram $bot,
        int $chatId,
        array $subject,
        ?array $viewer,
        ?InlineKeyboardMarkup $keyboard = null,
        ?string $keyboardAnchorText = null,
        ?string $emptyAboutFallback = null,
    ): void {
        $this->sendCard(
            $bot,
            $chatId,
            $subject,
            $viewer,
            false,
            $keyboard,
            null,
            $keyboardAnchorText,
            hideTelegramLine: true,
            emptyAboutFallback: $emptyAboutFallback,
        );
    }

    public function sendCard(
        Nutgram $bot,
        int $chatId,
        array $subject,
        ?array $viewer,
        bool $viewerIsAdmin,
        ?InlineKeyboardMarkup $keyboard = null,
        ?string $prefixHtml = null,
        ?string $keyboardAnchorText = null,
        bool $hideTelegramLine = false,
        ?string $emptyAboutFallback = null,
    ): void {
        $header = $this->buildHeaderHtml($subject, $viewer, $viewerIsAdmin, $hideTelegramLine);
        if ($prefixHtml !== null && $prefixHtml !== '') {
            $header = $prefixHtml . "\n\n" . $header;
        }

        $aboutHtml = trim((string) ($subject['about_text'] ?? ''));
        if ($aboutHtml === '' && $emptyAboutFallback !== null && !$this->subjectHasPublicContent($subject)) {
            $aboutHtml = TelegramHtml::escape($emptyAboutFallback);
        }
        $captionPlan = $this->planPhotoCaption($header, $aboutHtml);

        $photoIds = array_map(
            static fn (array $row): string => (string) $row['telegram_file_id'],
            $this->photos->listForUser((int) ($subject['id'] ?? 0)),
        );

        if ($photoIds === []) {
            $this->sendTextMessage(
                $bot,
                $chatId,
                $captionPlan['full_text'],
                $keyboard,
                ParseMode::HTML,
                true,
            );

            return;
        }

        $caption = $captionPlan['caption'];

        if (count($photoIds) === 1) {
            $this->sendPhotoMessage($bot, $chatId, $photoIds[0], $caption);
            $this->sendAboutFollowUp($bot, $chatId, $captionPlan['separate_about'], $keyboard, $keyboardAnchorText);

            return;
        }

        $media = [];
        foreach ($photoIds as $index => $fileId) {
            if ($index === 0) {
                $media[] = InputMediaPhoto::make(
                    media: $fileId,
                    caption: $caption,
                    parse_mode: ParseMode::HTML,
                );
            } else {
                $media[] = InputMediaPhoto::make(media: $fileId);
            }
        }

        $this->sendMediaGroup($bot, $chatId, $media);
        $this->sendAboutFollowUp($bot, $chatId, $captionPlan['separate_about'], $keyboard, $keyboardAnchorText);
    }

    /**
     * @return array{caption: string, separate_about: ?string, full_text: string}
     */
    private function planPhotoCaption(string $headerHtml, string $aboutHtml): array
    {
        if ($aboutHtml === '') {
            return [
                'caption' => $headerHtml,
                'separate_about' => null,
                'full_text' => $headerHtml,
            ];
        }

        $combined = $headerHtml . "\n\n" . $aboutHtml;
        if (TelegramHtml::visibleLength($combined) <= self::CAPTION_LIMIT) {
            return [
                'caption' => $combined,
                'separate_about' => null,
                'full_text' => $combined,
            ];
        }

        $marker = TelegramHtml::escape($this->texts->get('profile.card_about_below'));
        $caption = $headerHtml . "\n\n" . $marker;
        if (TelegramHtml::visibleLength($caption) > self::CAPTION_LIMIT) {
            $caption = $headerHtml;
        }

        return [
            'caption' => $caption,
            'separate_about' => $aboutHtml,
            'full_text' => $combined,
        ];
    }

    private function sendAboutFollowUp(
        Nutgram $bot,
        int $chatId,
        ?string $separateAbout,
        ?InlineKeyboardMarkup $keyboard,
        ?string $keyboardAnchorText,
    ): void {
        if ($separateAbout !== null && $separateAbout !== '') {
            $this->sendTextMessage($bot, $chatId, $separateAbout, $keyboard, ParseMode::HTML, true);

            return;
        }

        if ($keyboard !== null) {
            $anchor = $keyboardAnchorText ?? $this->texts->get('profile.card_keyboard_default');
            $this->sendTextMessage($bot, $chatId, $anchor, $keyboard, null, true);
        }
    }

    private function sendTextMessage(
        Nutgram $bot,
        int $chatId,
        string $text,
        ?InlineKeyboardMarkup $keyboard = null,
        ?ParseMode $parseMode = null,
        bool $disableLinkPreview = false,
    ): void {
        try {
            $message = SafeTelegram::sendMessage(
                $bot,
                $text,
                $chatId,
                $keyboard,
                $parseMode,
                $disableLinkPreview,
            );
            if ($message === null) {
                ErrorLog::note($this->config, 'profile card sendMessage returned empty', [
                    'chat_id' => (string) $chatId,
                ]);
            }
        } catch (\Throwable $e) {
            ErrorLog::note($this->config, 'profile card sendMessage failed: ' . $e->getMessage(), [
                'chat_id' => (string) $chatId,
            ]);
        }
    }

    private function sendPhotoMessage(Nutgram $bot, int $chatId, string $fileId, string $caption): void
    {
        try {
            SafeTelegram::call(static function () use ($bot, $chatId, $fileId, $caption): void {
                $bot->sendPhoto(
                    photo: $fileId,
                    chat_id: $chatId,
                    caption: $caption,
                    parse_mode: ParseMode::HTML,
                );
            });
        } catch (\Throwable $e) {
            ErrorLog::note($this->config, 'profile card sendPhoto failed: ' . $e->getMessage(), [
                'chat_id' => (string) $chatId,
            ]);
        }
    }

    /**
     * @param list<InputMediaPhoto> $media
     */
    private function sendMediaGroup(Nutgram $bot, int $chatId, array $media): void
    {
        try {
            SafeTelegram::call(static function () use ($bot, $chatId, $media): void {
                $bot->sendMediaGroup(media: $media, chat_id: $chatId);
            });
        } catch (\Throwable $e) {
            ErrorLog::note($this->config, 'profile card sendMediaGroup failed: ' . $e->getMessage(), [
                'chat_id' => (string) $chatId,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $subject
     */
    private function subjectHasPublicContent(array $subject): bool
    {
        if (trim((string) ($subject['about_text'] ?? '')) !== '') {
            return true;
        }
        if (trim((string) ($subject['real_first_name'] ?? '')) !== ''
            || trim((string) ($subject['real_last_name'] ?? '')) !== '') {
            return true;
        }
        $day = (int) ($subject['birth_day'] ?? 0);
        $month = (int) ($subject['birth_month'] ?? 0);
        if ($day > 0 && $month > 0) {
            return true;
        }

        return $this->photos->listForUser((int) ($subject['id'] ?? 0)) !== [];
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