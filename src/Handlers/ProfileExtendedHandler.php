<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Telegram\CallbackUi;
use App\Telegram\InlineMenuHelper;
use App\Telegram\MenuReplyHelper;
use App\Telegram\MemeMediaExtractor;
use App\Telegram\SafeTelegram;
use App\Telegram\TelegramHtml;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\Message\Message;

final class ProfileExtendedHandler
{
    public const FLOW_REAL_NAME = 'profile_real_name';

    public const FLOW_BIRTHDAY = 'profile_birthday';

    public const FLOW_ABOUT = 'profile_about';

    public const FLOW_PHOTOS = 'profile_photos';

    private const REAL_NAME_MAX = 50;

    public static function profileActionKeyboard(ProfileIntroDeps $deps): InlineKeyboardMarkup
    {
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make($deps->texts->get('profile.button_real_name'), callback_data: 'prf:rf'),
                InlineKeyboardButton::make($deps->texts->get('profile.button_birthday'), callback_data: 'prf:bd'),
            )
            ->addRow(
                InlineKeyboardButton::make($deps->texts->get('profile.button_photos'), callback_data: 'prf:ph'),
                InlineKeyboardButton::make($deps->texts->get('profile.button_about'), callback_data: 'prf:ab'),
            )
            ->addRow(
                InlineKeyboardButton::make($deps->texts->get('profile.button_preview'), callback_data: 'prf:vw'),
            );

        return $keyboard;
    }

    public static function missingRealNameHint(ProfileIntroDeps $deps, array $user): string
    {
        if ($deps->users->hasRealFirstName($user)) {
            return '';
        }

        return "\n\n" . $deps->texts->get('profile.real_name_hint');
    }

    public static function handleCallback(
        Nutgram $bot,
        ProfileIntroDeps $deps,
        string $data,
        int $actorTelegramId,
    ): bool {
        if (!str_starts_with($data, 'prf:')) {
            return false;
        }

        $extended = [
            'prf:rf', 'prf:bd', 'prf:ph', 'prf:ab', 'prf:vw',
            'prf:back', 'prf:ab:n', 'prf:ab:e', 'prf:ab:a',
        ];
        if (!in_array($data, $extended, true)
            && !str_starts_with($data, 'prf:cl:')
            && !str_starts_with($data, 'prf:ph:')
        ) {
            return false;
        }

        $user = $deps->users->findByTelegramId($actorTelegramId);
        if ($user === null) {
            SafeTelegram::answerCallbackQuery($bot);

            return true;
        }

        if ($data === 'prf:back') {
            SafeTelegram::answerCallbackQuery($bot);
            self::reopenProfile($bot, $deps, $user);

            return true;
        }

        if ($data === 'prf:vw') {
            SafeTelegram::answerCallbackQuery($bot);
            CallbackUi::clearKeyboard($bot);
            self::sendPreview($bot, $deps, $user);

            return true;
        }

        if ($data === 'prf:rf') {
            SafeTelegram::answerCallbackQuery($bot);
            CallbackUi::clearKeyboard($bot);
            self::beginRealName($bot, $deps, $actorTelegramId);

            return true;
        }

        if ($data === 'prf:bd') {
            SafeTelegram::answerCallbackQuery($bot);
            CallbackUi::clearKeyboard($bot);
            self::beginBirthday($bot, $deps, $actorTelegramId);

            return true;
        }

        if ($data === 'prf:ab') {
            SafeTelegram::answerCallbackQuery($bot);
            CallbackUi::clearKeyboard($bot);
            self::openAboutEntry($bot, $deps, $actorTelegramId, $user);

            return true;
        }

        if ($data === 'prf:ab:n') {
            SafeTelegram::answerCallbackQuery($bot);
            self::beginAboutFresh($bot, $deps, $actorTelegramId);

            return true;
        }

        if ($data === 'prf:ab:e') {
            SafeTelegram::answerCallbackQuery($bot);
            self::beginAboutEdit($bot, $deps, $actorTelegramId, $user);

            return true;
        }

        if ($data === 'prf:ab:a') {
            $deps->flows->set($actorTelegramId, self::FLOW_ABOUT, ['mode' => 'append']);
            SafeTelegram::answerCallbackQuery($bot, [
                'text' => $deps->texts->get('profile.about_append_mode_hint'),
            ]);

            return true;
        }

        if ($data === 'prf:ph') {
            SafeTelegram::answerCallbackQuery($bot);
            CallbackUi::clearKeyboard($bot);
            self::openPhotosMenu($bot, $deps, $user, $actorTelegramId);

            return true;
        }

        if ($data === 'prf:cl:rf') {
            $deps->users->updateRealName((int) $user['id'], null, null);
            SafeTelegram::answerCallbackQuery($bot, ['text' => $deps->texts->get('profile.field_cleared')]);
            self::reopenProfile($bot, $deps, $user);

            return true;
        }

        if ($data === 'prf:cl:bd') {
            $deps->users->updateBirthday((int) $user['id'], null, null, null);
            SafeTelegram::answerCallbackQuery($bot, ['text' => $deps->texts->get('profile.field_cleared')]);
            self::reopenProfile($bot, $deps, $user);

            return true;
        }

        if ($data === 'prf:cl:ab') {
            $deps->users->updateAboutText((int) $user['id'], null);
            SafeTelegram::answerCallbackQuery($bot, ['text' => $deps->texts->get('profile.field_cleared')]);
            self::reopenProfile($bot, $deps, $user);

            return true;
        }

        if ($data === 'prf:ph:rm') {
            $deps->profilePhotos->deleteAllForUser((int) $user['id']);
            SafeTelegram::answerCallbackQuery($bot, ['text' => $deps->texts->get('profile.photos_cleared')]);
            self::openPhotosMenu($bot, $deps, $user, $actorTelegramId);

            return true;
        }

        if ($data === 'prf:ph:ok') {
            $deps->flows->clear($actorTelegramId);
            SafeTelegram::answerCallbackQuery($bot, ['text' => $deps->texts->get('profile.photos_saved_done')]);
            self::reopenProfile($bot, $deps, $user);

            return true;
        }

        return false;
    }

    public static function handleFlowMessage(
        Nutgram $bot,
        ProfileIntroDeps $deps,
        int $telegramId,
        string $text,
        ?string $htmlBody = null,
    ): bool {
        $state = $deps->flows->get($telegramId);
        if ($state === null) {
            return false;
        }

        $flow = (string) ($state['flow'] ?? '');
        if ($flow === self::FLOW_REAL_NAME) {
            return self::handleRealNameInput($bot, $deps, $telegramId, $text);
        }
        if ($flow === self::FLOW_BIRTHDAY) {
            return self::handleBirthdayInput($bot, $deps, $telegramId, $text);
        }
        if ($flow === self::FLOW_ABOUT) {
            return self::handleAboutInput($bot, $deps, $telegramId, $text, $htmlBody, $state);
        }

        return false;
    }

    public static function handlePhotoMessage(Nutgram $bot, ProfileIntroDeps $deps, Message $message, int $telegramId): bool
    {
        $state = $deps->flows->get($telegramId);
        if ($state === null || ($state['flow'] ?? '') !== self::FLOW_PHOTOS) {
            return false;
        }

        if ($message->photo === null || $message->photo === []) {
            if ($message->animation !== null || $message->document !== null) {
                SafeTelegram::sendMessage($bot, $deps->texts->get('profile.photos_invalid_type'));
            }

            return true;
        }

        $user = $deps->users->findByTelegramId($telegramId);
        if ($user === null) {
            $deps->flows->clear($telegramId);

            return true;
        }

        $media = MemeMediaExtractor::fromMessage($message);
        if ($media === null || $media['media_type'] !== 'photo') {
            SafeTelegram::sendMessage($bot, $deps->texts->get('profile.photos_invalid_type'));

            return true;
        }

        $userId = (int) $user['id'];
        $position = $deps->profilePhotos->addPhoto($userId, $media['file_id']);
        if ($position === null) {
            SafeTelegram::sendMessage($bot, $deps->texts->get('profile.photos_limit'));

            return true;
        }

        SafeTelegram::sendMessage(
            $bot,
            $deps->texts->get('profile.photos_saved', [
                'n' => (string) $position,
                'max' => (string) $deps->profilePhotos::MAX_PHOTOS,
            ]),
        );

        $fresh = $deps->users->findById($userId) ?? $user;
        $deps->achievements?->onIntroOrProfileUpdated($fresh);

        return true;
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function sendPreview(Nutgram $bot, ProfileIntroDeps $deps, array $user): void
    {
        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make($deps->texts->get('profile.button_back_to_profile'), callback_data: 'prf:back'),
        );

        $deps->cards->sendCard(
            $bot,
            (int) ($user['telegram_id'] ?? $bot->chatId() ?? 0),
            $user,
            null,
            false,
            $keyboard,
            null,
            $deps->texts->get('profile.preview_keyboard_anchor'),
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function openAboutEntry(Nutgram $bot, ProfileIntroDeps $deps, int $telegramId, array $user): void
    {
        $about = trim((string) ($user['about_text'] ?? ''));
        if ($about === '') {
            self::beginAboutFresh($bot, $deps, $telegramId);

            return;
        }

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make($deps->texts->get('profile.about_mode_fresh'), callback_data: 'prf:ab:n'),
                InlineKeyboardButton::make($deps->texts->get('profile.about_mode_edit'), callback_data: 'prf:ab:e'),
            );
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->interactiveMenus,
            $telegramId,
            $deps->texts->get('profile.about_choose_mode'),
            InlineMenuHelper::appendFooter($keyboard, $deps->texts),
        );
    }

    private static function beginAboutFresh(Nutgram $bot, ProfileIntroDeps $deps, int $telegramId): void
    {
        $deps->flows->set($telegramId, self::FLOW_ABOUT, ['mode' => 'fresh']);
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->interactiveMenus,
            $telegramId,
            $deps->texts->get('profile.ask_about'),
            self::fieldEditKeyboard($deps, 'prf:cl:ab'),
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function beginAboutEdit(Nutgram $bot, ProfileIntroDeps $deps, int $telegramId, array $user): void
    {
        $stored = trim((string) ($user['about_text'] ?? ''));
        if ($stored !== '') {
            SafeTelegram::sendMessage($bot, $stored, $telegramId, null, ParseMode::HTML, true);
        }

        $deps->flows->set($telegramId, self::FLOW_ABOUT, ['mode' => 'replace']);
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->interactiveMenus,
            $telegramId,
            $deps->texts->get('profile.ask_about_edit'),
            self::aboutEditKeyboard($deps),
        );
    }

    private static function beginRealName(Nutgram $bot, ProfileIntroDeps $deps, int $telegramId): void
    {
        $deps->flows->set($telegramId, self::FLOW_REAL_NAME, []);
        $keyboard = self::fieldEditKeyboard($deps, 'prf:cl:rf');
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->interactiveMenus,
            $telegramId,
            $deps->texts->get('profile.ask_real_name'),
            $keyboard,
        );
    }

    private static function beginBirthday(Nutgram $bot, ProfileIntroDeps $deps, int $telegramId): void
    {
        $deps->flows->set($telegramId, self::FLOW_BIRTHDAY, []);
        $keyboard = self::fieldEditKeyboard($deps, 'prf:cl:bd');
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->interactiveMenus,
            $telegramId,
            $deps->texts->get('profile.ask_birthday'),
            $keyboard,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function openPhotosMenu(Nutgram $bot, ProfileIntroDeps $deps, array $user, int $telegramId): void
    {
        $deps->flows->set($telegramId, self::FLOW_PHOTOS, []);
        $count = $deps->profilePhotos->countForUser((int) $user['id']);
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make($deps->texts->get('profile.photos_done'), callback_data: 'prf:ph:ok'),
            )
            ->addRow(
                InlineKeyboardButton::make($deps->texts->get('profile.photos_clear_all'), callback_data: 'prf:ph:rm'),
            );
        $keyboard = InlineMenuHelper::appendFooter($keyboard, $deps->texts);
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->interactiveMenus,
            $telegramId,
            $deps->texts->get('profile.ask_photos', [
                'count' => (string) $count,
                'max' => (string) $deps->profilePhotos::MAX_PHOTOS,
            ]),
            $keyboard,
        );
    }

    private static function fieldEditKeyboard(ProfileIntroDeps $deps, string $clearCallback): InlineKeyboardMarkup
    {
        return InlineMenuHelper::appendFooter(
            InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make($deps->texts->get('profile.button_clear_field'), callback_data: $clearCallback),
            ),
            $deps->texts,
        );
    }

    private static function aboutEditKeyboard(ProfileIntroDeps $deps): InlineKeyboardMarkup
    {
        return InlineMenuHelper::appendFooter(
            InlineKeyboardMarkup::make()
                ->addRow(
                    InlineKeyboardButton::make($deps->texts->get('profile.about_append'), callback_data: 'prf:ab:a'),
                )
                ->addRow(
                    InlineKeyboardButton::make($deps->texts->get('profile.button_clear_field'), callback_data: 'prf:cl:ab'),
                ),
            $deps->texts,
        );
    }

    private static function handleRealNameInput(Nutgram $bot, ProfileIntroDeps $deps, int $telegramId, string $text): bool
    {
        $parts = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($parts === []) {
            SafeTelegram::sendMessage($bot, $deps->texts->get('profile.real_name_invalid'));

            return true;
        }

        $first = (string) array_shift($parts);
        $last = trim(implode(' ', $parts));
        if (mb_strlen($first) > self::REAL_NAME_MAX || mb_strlen($last) > self::REAL_NAME_MAX) {
            SafeTelegram::sendMessage($bot, $deps->texts->get('profile.real_name_invalid'));

            return true;
        }

        $user = $deps->users->findByTelegramId($telegramId);
        if ($user === null) {
            $deps->flows->clear($telegramId);

            return true;
        }

        $deps->users->updateRealName((int) $user['id'], $first, $last !== '' ? $last : null);
        $deps->flows->clear($telegramId);
        $fresh = $deps->users->findById((int) $user['id']) ?? $user;
        $deps->achievements?->onIntroOrProfileUpdated($fresh);
        MenuReplyHelper::sendWithMenu($bot, $deps->texts, $fresh, $deps->texts->get('profile.real_name_saved'));
        ProfileHandler::openProfileFromDeps($bot, $deps, $fresh);

        return true;
    }

    private static function handleBirthdayInput(Nutgram $bot, ProfileIntroDeps $deps, int $telegramId, string $text): bool
    {
        $year = (int) (new \DateTimeImmutable('now', new \DateTimeZone($deps->config->timezone)))->format('Y');
        $parsed = $deps->birthdays->parseInput($text, $year);
        if ($parsed === null) {
            SafeTelegram::sendMessage($bot, $deps->texts->get('profile.birthday_invalid'));

            return true;
        }

        $user = $deps->users->findByTelegramId($telegramId);
        if ($user === null) {
            $deps->flows->clear($telegramId);

            return true;
        }

        $deps->users->updateBirthday(
            (int) $user['id'],
            $parsed['day'],
            $parsed['month'],
            $parsed['year'],
        );
        $deps->flows->clear($telegramId);
        $fresh = $deps->users->findById((int) $user['id']) ?? $user;
        $deps->achievements?->onIntroOrProfileUpdated($fresh);
        MenuReplyHelper::sendWithMenu($bot, $deps->texts, $fresh, $deps->texts->get('profile.birthday_saved'));
        ProfileHandler::openProfileFromDeps($bot, $deps, $fresh);

        return true;
    }

    /**
     * @param array{flow: string, context: array<string, mixed>} $state
     */
    private static function handleAboutInput(
        Nutgram $bot,
        ProfileIntroDeps $deps,
        int $telegramId,
        string $text,
        ?string $htmlBody,
        array $state,
    ): bool {
        $trimmed = trim($text);
        if ($trimmed === '') {
            SafeTelegram::sendMessage($bot, $deps->texts->get('profile.about_empty'));

            return true;
        }

        $mode = (string) ($state['context']['mode'] ?? 'fresh');
        $user = $deps->users->findByTelegramId($telegramId);
        if ($user === null) {
            $deps->flows->clear($telegramId);

            return true;
        }

        $max = TelegramHtml::ABOUT_MAX_VISIBLE_CHARS;
        $fragment = TelegramHtml::sanitizeUserHtml($htmlBody, $trimmed);

        if ($mode === 'append') {
            $existing = trim((string) ($user['about_text'] ?? ''));
            $combinedVisible = mb_strlen(TelegramHtml::plainText($existing))
                + ($existing !== '' ? 1 : 0)
                + mb_strlen($trimmed);
            if ($combinedVisible > $max) {
                SafeTelegram::sendMessage($bot, $deps->texts->get('profile.about_too_long_combined', [
                    'n' => (string) $combinedVisible,
                    'max' => (string) $max,
                    'diff' => (string) ($combinedVisible - $max),
                ]));

                return true;
            }

            $stored = $existing !== '' ? $existing . "\n" . $fragment : $fragment;
        } else {
            if (mb_strlen($trimmed) > $max) {
                SafeTelegram::sendMessage($bot, $deps->texts->get('profile.about_too_long', [
                    'n' => (string) mb_strlen($trimmed),
                    'max' => (string) $max,
                    'diff' => (string) (mb_strlen($trimmed) - $max),
                ]));

                return true;
            }

            $stored = $fragment;
        }

        $deps->users->updateAboutText((int) $user['id'], $stored);
        $deps->flows->clear($telegramId);
        $fresh = $deps->users->findById((int) $user['id']) ?? $user;
        $deps->achievements?->onIntroOrProfileUpdated($fresh);
        MenuReplyHelper::sendWithMenu($bot, $deps->texts, $fresh, $deps->texts->get('profile.about_saved'));
        ProfileHandler::openProfileFromDeps($bot, $deps, $fresh);

        return true;
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function reopenProfile(Nutgram $bot, ProfileIntroDeps $deps, array $user): void
    {
        ProfileHandler::openProfileFromDeps(
            $bot,
            $deps,
            $deps->users->findById((int) $user['id']) ?? $user,
        );
    }
}