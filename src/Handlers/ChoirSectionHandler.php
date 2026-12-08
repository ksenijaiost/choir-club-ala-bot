<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Domain\VoicePart;
use App\Telegram\CallbackUi;
use App\Telegram\InlineMenuHelper;
use App\Telegram\MenuKeyboard;
use App\Telegram\SafeTelegram;
use App\Telegram\TelegramHtml;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class ChoirSectionHandler
{
    public const HOME = 'chr:h';

    public const FLOW_SEARCH_NAME = 'choir_search_name';

    public const FLOW_SEARCH_USERNAME = 'choir_search_username';

    public const CTX_RESULTS = 'choir_result_ids';

    public static function register(Nutgram $bot, ChoirSectionDeps $deps): void
    {
        $bot->onCommand('choir', static function (Nutgram $bot) use ($deps): void {
            if ($bot->chat()?->type !== ChatType::PRIVATE) {
                return;
            }

            $telegramId = $bot->userId();
            if ($telegramId === null) {
                return;
            }

            $user = $deps->profile->users->findByTelegramId($telegramId);
            if ($user === null || ($user['status'] ?? '') !== UserStatus::ACTIVE) {
                return;
            }

            self::openHome($bot, $deps, $user);
        });
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function openHome(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.button_intro'),
                callback_data: 'chr:i',
            ))
            ->addRow(InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.button_find'),
                callback_data: 'chr:fn',
            ))
            ->addRow(InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.button_conductor'),
                callback_data: 'chr:cd',
            ))
            ->addRow(InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.button_about'),
                callback_data: 'chr:ab',
            ));

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $deps->profile->texts);

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            (int) ($user['telegram_id'] ?? 0),
            $deps->profile->texts->get('choir.hub_title'),
            $keyboard,
        );
    }

    public static function handleCallback(
        Nutgram $bot,
        ChoirSectionDeps $deps,
        string $data,
        int $actorTelegramId,
    ): bool {
        if (!str_starts_with($data, 'chr:')) {
            return false;
        }

        $user = $deps->profile->users->findByTelegramId($actorTelegramId);
        if ($user === null || ($user['status'] ?? '') !== UserStatus::ACTIVE) {
            SafeTelegram::answerCallbackQuery($bot);

            return true;
        }

        SafeTelegram::answerCallbackQuery($bot);

        if ($data === self::HOME) {
            self::openHome($bot, $deps, $user);

            return true;
        }

        if ($data === 'chr:i') {
            IntroDayHandler::deliver(
                $bot,
                $deps->profile,
                $user,
                self::HOME,
                $deps->profile->texts->get('choir.back_to_hub'),
            );

            return true;
        }

        if ($data === 'chr:fn') {
            self::openFindMenu($bot, $deps, $user);

            return true;
        }

        if ($data === 'chr:fna') {
            self::startNameSearch($bot, $deps, $user);

            return true;
        }

        if ($data === 'chr:ftg') {
            self::startUsernameSearch($bot, $deps, $user);

            return true;
        }

        if ($data === 'chr:fp') {
            self::openPartPicker($bot, $deps, $user);

            return true;
        }

        if (preg_match('/^chr:fpp:([^:]+):(\d+)$/', $data, $m) === 1) {
            $part = $m[1];
            if (!VoicePart::isValid($part)) {
                return true;
            }
            self::sendPartMemberList($bot, $deps, $user, $part, (int) $m[2]);

            return true;
        }

        if (preg_match('/^chr:fu:(\d+):([pr])$/', $data, $m) === 1) {
            self::sendMemberCard($bot, $deps, $user, (int) $m[1], $m[2]);

            return true;
        }

        if ($data === 'chr:br') {
            self::showStoredResults($bot, $deps, $user);

            return true;
        }

        if ($data === 'chr:cd') {
            self::openConductorSection($bot, $deps, $user);

            return true;
        }

        if (preg_match('/^chr:cdu:(\d+)$/', $data, $m) === 1) {
            self::sendConductorCard($bot, $deps, $user, (int) $m[1]);

            return true;
        }

        if ($data === 'chr:ab') {
            self::openAboutChoir($bot, $deps, $user);

            return true;
        }

        if ($data === 'chr:ah') {
            self::sendHistory($bot, $deps, $user);

            return true;
        }

        if ($data === 'chr:af' || $data === 'chr:afm') {
            self::sendFact($bot, $deps, $user, $data === 'chr:afm');

            return true;
        }

        if (str_starts_with($data, 'chr:mg')) {
            return ChoirInfoAdminHandler::handleManageCallback($bot, $deps, $user, $data);
        }

        return true;
    }

    public static function handleFlowMessage(
        Nutgram $bot,
        ChoirSectionDeps $deps,
        int $telegramId,
        string $text,
    ): bool {
        $state = $deps->profile->flows->get($telegramId);
        if ($state === null) {
            return false;
        }

        $flow = (string) ($state['flow'] ?? '');
        if ($flow === self::FLOW_SEARCH_NAME) {
            return self::finishNameSearch($bot, $deps, $telegramId, $text);
        }
        if ($flow === self::FLOW_SEARCH_USERNAME) {
            return self::finishUsernameSearch($bot, $deps, $telegramId, $text);
        }

        if (!ChoirInfoAdminHandler::isManageFlow($flow)) {
            return false;
        }

        return ChoirInfoAdminHandler::handleFlowMessage($bot, $deps, $telegramId, $text, $state);
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function openFindMenu(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.find_by_part'),
                callback_data: 'chr:fp',
            ))
            ->addRow(InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.find_by_name'),
                callback_data: 'chr:fna',
            ))
            ->addRow(InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.find_by_username'),
                callback_data: 'chr:ftg',
            ));

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $deps->profile->texts, self::HOME);

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            (int) ($user['telegram_id'] ?? 0),
            $deps->profile->texts->get('choir.find_title'),
            $keyboard,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function openPartPicker(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $keyboard = InlineKeyboardMarkup::make();
        $row = [];
        foreach (VoicePart::CODES as $code) {
            $row[] = InlineKeyboardButton::make(
                $deps->profile->texts->get('parts.' . $code),
                callback_data: 'chr:fpp:' . $code . ':0',
            );
            if (count($row) === 2) {
                $keyboard = $keyboard->addRow(...$row);
                $row = [];
            }
        }
        if ($row !== []) {
            $keyboard = $keyboard->addRow(...$row);
        }
        $conductors = $deps->memberSearch->listConductors();
        if ($conductors !== []) {
            $label = count($conductors) === 1
                ? $deps->profile->texts->get('choir.conductor_pick_single')
                : $deps->profile->texts->get('choir.conductor_pick_list');
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make($label, callback_data: 'chr:cd'),
            );
        }

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $deps->profile->texts, self::HOME);

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            (int) ($user['telegram_id'] ?? 0),
            $deps->profile->texts->get('choir.find_part_pick'),
            $keyboard,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function sendPartMemberList(
        Nutgram $bot,
        ChoirSectionDeps $deps,
        array $user,
        string $part,
        int $page,
    ): void {
        $all = $deps->memberSearch->listByVoicePart($part);
        $slice = InlineMenuHelper::pageSlice($all, $page);
        $partLabel = $deps->profile->texts->get('parts.' . $part);

        if ($all === []) {
            SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.find_part_empty', ['part' => $partLabel]));

            return;
        }

        $keyboard = InlineKeyboardMarkup::make();
        foreach ($slice as $member) {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    (string) $member['display_name'],
                    callback_data: 'chr:fu:' . (int) $member['id'] . ':p',
                ),
            );
        }

        $keyboard = InlineMenuHelper::appendPaginationAndFooter(
            $keyboard,
            $deps->profile->texts,
            $page,
            count($all),
            'chr:fpp:' . $part . ':',
            self::HOME,
        );

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            (int) ($user['telegram_id'] ?? 0),
            $deps->profile->texts->get('choir.find_part_list', ['part' => $partLabel]),
            $keyboard,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function startNameSearch(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $telegramId = (int) ($user['telegram_id'] ?? 0);
        $deps->profile->flows->set($telegramId, self::FLOW_SEARCH_NAME, []);
        $keyboard = MenuKeyboard::forUser($deps->profile->texts, $user);
        SafeTelegram::sendMessage(
            $bot,
            $deps->profile->texts->get('choir.find_name_prompt'),
            $telegramId,
            $keyboard,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function startUsernameSearch(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $telegramId = (int) ($user['telegram_id'] ?? 0);
        $deps->profile->flows->set($telegramId, self::FLOW_SEARCH_USERNAME, []);
        $keyboard = MenuKeyboard::forUser($deps->profile->texts, $user);
        SafeTelegram::sendMessage(
            $bot,
            $deps->profile->texts->get('choir.find_username_prompt'),
            $telegramId,
            $keyboard,
        );
    }

    private static function finishNameSearch(Nutgram $bot, ChoirSectionDeps $deps, int $telegramId, string $text): bool
    {
        if ($text === $deps->profile->texts->get('buttons.cancel')) {
            $deps->profile->flows->clear($telegramId);
            $user = $deps->profile->users->findByTelegramId($telegramId);
            if ($user !== null) {
                self::openFindMenu($bot, $deps, $user);
            }

            return true;
        }

        $user = $deps->profile->users->findByTelegramId($telegramId);
        if ($user === null) {
            $deps->profile->flows->clear($telegramId);

            return true;
        }

        $deps->profile->flows->clear($telegramId);
        self::presentSearchResult($bot, $deps, $user, $deps->memberSearch->searchByName($text));

        return true;
    }

    private static function finishUsernameSearch(Nutgram $bot, ChoirSectionDeps $deps, int $telegramId, string $text): bool
    {
        if ($text === $deps->profile->texts->get('buttons.cancel')) {
            $deps->profile->flows->clear($telegramId);
            $user = $deps->profile->users->findByTelegramId($telegramId);
            if ($user !== null) {
                self::openFindMenu($bot, $deps, $user);
            }

            return true;
        }

        $user = $deps->profile->users->findByTelegramId($telegramId);
        if ($user === null) {
            $deps->profile->flows->clear($telegramId);

            return true;
        }

        $deps->profile->flows->clear($telegramId);
        self::presentSearchResult($bot, $deps, $user, $deps->memberSearch->searchByUsername($text));

        return true;
    }

    /**
     * @param array<string, mixed> $user
     * @param array{status: string, users?: list<array<string, mixed>>} $result
     */
    private static function presentSearchResult(Nutgram $bot, ChoirSectionDeps $deps, array $user, array $result): void
    {
        $status = $result['status'] ?? 'none';
        if ($status === 'too_many') {
            SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.find_too_many'));

            return;
        }
        if ($status !== 'ok' || !isset($result['users'])) {
            SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.find_none'));

            return;
        }

        /** @var list<array<string, mixed>> $users */
        $users = $result['users'];
        if (count($users) === 1) {
            self::sendMemberCard($bot, $deps, $user, (int) $users[0]['id'], 'r');

            return;
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $users);
        $deps->profile->flows->set((int) $user['telegram_id'], 'choir_results_idle', [self::CTX_RESULTS => $ids]);

        $keyboard = InlineKeyboardMarkup::make();
        foreach ($users as $row) {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    $deps->memberSearch->resultButtonLabel($row),
                    callback_data: 'chr:fu:' . (int) $row['id'] . ':r',
                ),
            );
        }
        $keyboard = InlineMenuHelper::appendFooter($keyboard, $deps->profile->texts, self::HOME);

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            (int) ($user['telegram_id'] ?? 0),
            $deps->profile->texts->get('choir.find_results_header'),
            $keyboard,
        );
    }

    /**
     * @param array<string, mixed> $viewer
     */
    private static function sendMemberCard(
        Nutgram $bot,
        ChoirSectionDeps $deps,
        array $viewer,
        int $targetId,
        string $backContext,
    ): void {
        $subject = $deps->profile->users->findById($targetId);
        if ($subject === null || ($subject['status'] ?? '') !== UserStatus::ACTIVE) {
            SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.find_none'));

            return;
        }

        $keyboard = InlineKeyboardMarkup::make();
        if ($backContext === 'r') {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    $deps->profile->texts->get('choir.back_to_results'),
                    callback_data: 'chr:br',
                ),
            );
        }
        $keyboard = $keyboard->addRow(
            InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.back_to_hub'),
                callback_data: self::HOME,
            ),
        );

        $deps->profile->cards->sendPeerCard(
            $bot,
            (int) ($viewer['telegram_id'] ?? 0),
            $subject,
            $viewer,
            $keyboard,
            $deps->profile->texts->get('choir.card_keyboard_anchor'),
            $deps->profile->texts->get('choir.profile_empty_about'),
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function showStoredResults(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $state = $deps->profile->flows->get((int) ($user['telegram_id'] ?? 0));
        $ids = is_array($state['context'][self::CTX_RESULTS] ?? null)
            ? $state['context'][self::CTX_RESULTS]
            : [];

        if ($ids === []) {
            self::openFindMenu($bot, $deps, $user);

            return;
        }

        $users = [];
        foreach ($ids as $id) {
            $row = $deps->profile->users->findById((int) $id);
            if ($row !== null && ($row['status'] ?? '') === UserStatus::ACTIVE) {
                $users[] = $row;
            }
        }

        self::presentSearchResult($bot, $deps, $user, ['status' => 'ok', 'users' => $users]);
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function openConductorSection(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $conductors = $deps->memberSearch->listConductors();
        if ($conductors === []) {
            SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.conductor_none'));

            return;
        }

        if (count($conductors) === 1) {
            self::sendConductorCard($bot, $deps, $user, (int) $conductors[0]['id']);

            return;
        }

        $keyboard = InlineKeyboardMarkup::make();
        foreach ($conductors as $row) {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    (string) $row['display_name'],
                    callback_data: 'chr:cdu:' . (int) $row['id'],
                ),
            );
        }
        $keyboard = InlineMenuHelper::appendFooter($keyboard, $deps->profile->texts, self::HOME);

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            (int) ($user['telegram_id'] ?? 0),
            $deps->profile->texts->get('choir.conductor_pick_header'),
            $keyboard,
        );
    }

    /**
     * @param array<string, mixed> $viewer
     */
    private static function sendConductorCard(
        Nutgram $bot,
        ChoirSectionDeps $deps,
        array $viewer,
        int $conductorId,
    ): void {
        $subject = $deps->profile->users->findById($conductorId);
        if ($subject === null || ($subject['role'] ?? '') !== UserRole::CONDUCTOR
            || ($subject['status'] ?? '') !== UserStatus::ACTIVE) {
            SafeTelegram::sendMessage($bot, $deps->profile->texts->get('choir.conductor_none'));

            return;
        }

        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.back_to_hub'),
                callback_data: self::HOME,
            ),
        );

        $empty = $deps->profile->texts->get('choir.conductor_empty_about');
        $deps->profile->cards->sendPeerCard(
            $bot,
            (int) ($viewer['telegram_id'] ?? 0),
            $subject,
            $viewer,
            $keyboard,
            $deps->profile->texts->get('choir.card_keyboard_anchor'),
            $empty,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function openAboutChoir(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.about_history'),
                callback_data: 'chr:ah',
            ))
            ->addRow(InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.about_fact'),
                callback_data: 'chr:af',
            ));

        if ($deps->profile->access->canManageChoirInfo($user)) {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    $deps->profile->texts->get('choir.about_manage'),
                    callback_data: 'chr:mg:h',
                ),
            );
        }

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $deps->profile->texts, self::HOME);

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            (int) ($user['telegram_id'] ?? 0),
            $deps->profile->texts->get('choir.about_title'),
            $keyboard,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function sendHistory(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        $info = $deps->choirInfo->get();
        $text = trim((string) ($info['history_text'] ?? ''));
        $photo = trim((string) ($info['history_photo_file_id'] ?? ''));
        $chatId = (int) ($user['telegram_id'] ?? 0);

        if ($text === '' && $photo === '') {
            $keyboard = self::backToAboutKeyboard($deps);
            InlineMenuHelper::sendInteractiveMenu(
                $bot,
                $deps->profile->interactiveMenus,
                $chatId,
                $deps->profile->texts->get('choir.history_placeholder'),
                $keyboard,
            );

            return;
        }

        $keyboard = self::backToAboutKeyboard($deps);
        if ($photo !== '') {
            if ($text !== '') {
                SafeTelegram::call(static function () use ($bot, $chatId, $photo, $text): void {
                    $bot->sendPhoto(
                        photo: $photo,
                        chat_id: $chatId,
                        caption: $text,
                        parse_mode: ParseMode::HTML,
                    );
                });
            } else {
                SafeTelegram::call(static function () use ($bot, $chatId, $photo): void {
                    $bot->sendPhoto(photo: $photo, chat_id: $chatId);
                });
            }
            InlineMenuHelper::sendInteractiveMenu(
                $bot,
                $deps->profile->interactiveMenus,
                $chatId,
                $deps->profile->texts->get('choir.history_anchor'),
                $keyboard,
            );

            return;
        }

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            $chatId,
            $text,
            $keyboard,
            parseMode: ParseMode::HTML,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function sendFact(Nutgram $bot, ChoirSectionDeps $deps, array $user, bool $more): void
    {
        $pick = $deps->factPicker->pickNext((int) ($user['id'] ?? 0));
        $chatId = (int) ($user['telegram_id'] ?? 0);

        if (($pick['status'] ?? '') !== 'ok' || !isset($pick['fact'])) {
            InlineMenuHelper::sendInteractiveMenu(
                $bot,
                $deps->profile->interactiveMenus,
                $chatId,
                $deps->profile->texts->get('choir.fact_placeholder'),
                self::backToAboutKeyboard($deps),
            );

            return;
        }

        $factText = trim((string) ($pick['fact']['fact_text'] ?? ''));
        $keyboard = self::backToAboutKeyboard($deps);
        if (($pick['allow_more'] ?? false) === true) {
            $keyboard = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make(
                    $deps->profile->texts->get('choir.fact_more'),
                    callback_data: 'chr:afm',
                ),
            );
            $keyboard = InlineMenuHelper::appendFooter(
                $keyboard,
                $deps->profile->texts,
                'chr:ab',
            );
        }

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $deps->profile->interactiveMenus,
            $chatId,
            $factText,
            $keyboard,
            parseMode: ParseMode::HTML,
        );
    }

    private static function backToAboutKeyboard(ChoirSectionDeps $deps): InlineKeyboardMarkup
    {
        $keyboard = InlineKeyboardMarkup::make()->addRow(
            InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.back_to_about'),
                callback_data: 'chr:ab',
            ),
            InlineKeyboardButton::make(
                $deps->profile->texts->get('choir.back_to_hub'),
                callback_data: self::HOME,
            ),
        );

        return InlineMenuHelper::appendFooter($keyboard, $deps->profile->texts, self::HOME);
    }

    public static function openManageOrHome(Nutgram $bot, ChoirSectionDeps $deps, array $user): void
    {
        if ($deps->profile->access->canManageChoirInfo($user)) {
            ChoirInfoAdminHandler::openManageHome($bot, $deps, $user);

            return;
        }

        self::openHome($bot, $deps, $user);
    }
}