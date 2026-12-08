<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Config;
use App\Domain\UserStatus;
use App\Services\VoicePartRules;
use App\Domain\VoicePart;
use App\Repositories\UserActionRepository;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Services\BotBlockedPresenter;
use App\Services\AdminChatCommandMessenger;
use App\Services\AdminChatMemberListPresenter;
use App\Services\MemberBlockService;
use App\Services\MemberExclusionService;
use App\Services\UserRolePresenter;
use App\Telegram\CallbackUi;
use App\Telegram\InlineMenuHelper;
use App\Telegram\InteractiveMenuService;
use App\Telegram\MenuKeyboard;
use App\Telegram\TelegramHtml;
use App\Text\TextRepository;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ParseMode;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class MembersAdminHandler
{
    public static function register(
        Nutgram $bot,
        TextRepository $texts,
        Config $config,
        UserRepository $users,
        AccessControl $access,
        MemberBlockService $blocks,
        MemberExclusionService $exclusions,
        UserActionRepository $userActions,
        InteractiveMenuService $interactiveMenus,
        BotBlockedPresenter $botBlocked,
    ): void {
        $bot->onCommand('members', function (Nutgram $bot) use ($texts, $users, $access, $interactiveMenus, $botBlocked): void {
            $chatId = $bot->chatId();
            if ($chatId !== null && $access->isAdminChatId($chatId)) {
                $user = AdminChatCommandHandler::resolveActor($bot, $access, $users);
                if ($user === null || !$access->hasConductorPrivileges($user)) {
                    return;
                }

                $presenter = new AdminChatMemberListPresenter($users, $texts, new UserRolePresenter($texts), $botBlocked);
                AdminChatCommandMessenger::sendHtmlChunks($bot, (int) $chatId, $presenter->buildMessageChunks());

                return;
            }

            $telegramId = $bot->userId();
            if ($telegramId === null) {
                return;
            }

            $user = $users->findByTelegramId($telegramId);
            if ($user === null) {
                return;
            }

            self::openFilterUi($bot, $texts, $access, $user, $interactiveMenus, $botBlocked);
        });
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function openFilterUi(
        Nutgram $bot,
        TextRepository $texts,
        AccessControl $access,
        array $user,
        InteractiveMenuService $interactiveMenus,
        ?BotBlockedPresenter $botBlocked = null,
    ): void {
        if (!$access->hasConductorPrivileges($user)) {
            $bot->sendMessage($texts->get('admin.only_conductor_or_owner'));

            return;
        }

        $keyboard = InlineKeyboardMarkup::make();
        $keyboard = $keyboard->addRow(
            InlineKeyboardButton::make(
                text: $texts->get('admin.members_filter_all'),
                callback_data: 'bl:f:all',
            ),
        );

        $row = [];
        foreach (VoicePart::CODES as $code) {
            $row[] = InlineKeyboardButton::make(
                text: $texts->get('parts.' . $code),
                callback_data: 'bl:f:' . $code,
            );
            if (count($row) === 2) {
                $keyboard = $keyboard->addRow(...$row);
                $row = [];
            }
        }
        if ($row !== []) {
            $keyboard = $keyboard->addRow(...$row);
        }

        $keyboard = $keyboard->addRow(
            InlineKeyboardButton::make(
                text: $texts->get('admin.members_blocked_list_button'),
                callback_data: 'bl:blk:0',
            ),
            InlineKeyboardButton::make(
                text: $texts->get('admin.members_excluded_list_button'),
                callback_data: 'bl:exl:0',
            ),
        );

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $texts);

        $ownerTelegramId = (int) ($user['telegram_id'] ?? $bot->userId() ?? 0);
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $ownerTelegramId,
            $texts->get('admin.members_pick_filter'),
            $keyboard,
            $bot->chatId() ?? $ownerTelegramId,
        );
    }

    public static function sendMemberList(
        Nutgram $bot,
        TextRepository $texts,
        UserRepository $users,
        InteractiveMenuService $interactiveMenus,
        int $ownerTelegramId,
        string $filter,
        int $page = 0,
        ?int $chatId = null,
        ?BotBlockedPresenter $botBlocked = null,
    ): void {
        $all = $users->listSingingMembersForAdmin($filter === 'all' ? null : $filter);
        $members = InlineMenuHelper::pageSlice($all, $page);
        $total = count($all);
        $filterLabel = $filter === 'all'
            ? $texts->get('admin.members_filter_all')
            : $texts->get('parts.' . $filter);

        if ($total === 0) {
            $bot->sendMessage($texts->get('admin.members_list_empty', ['filter' => $filterLabel]));

            return;
        }

        $lines = [
            $texts->get('admin.members_list_header', ['filter' => $filterLabel]),
        ];

        $roles = new UserRolePresenter($texts);

        $keyboard = InlineKeyboardMarkup::make();
        foreach ($members as $member) {
            $statusKey = ($member['status'] ?? '') === UserStatus::BLOCKED
                ? 'admin.member_status_blocked'
                : 'admin.member_status_active';
            $badge = $roles->singingRoleBadge($member);
            $name = ($botBlocked?->listNamePrefix($member) ?? '') . (string) $member['display_name'];
            $nameWithBadge = $badge !== '' ? $name . ' · ' . $badge : $name;
            $statusText = $texts->get($statusKey);

            if (VoicePartRules::isConductor($member)) {
                $lines[] = $texts->get('admin.member_row_leader', [
                    'name' => $nameWithBadge,
                    'status' => $statusText,
                ]);
            } else {
                $partCode = (string) ($member['voice_part'] ?? '');
                $partLabel = $partCode !== '' ? $texts->get('parts.' . $partCode) : '—';
                $lines[] = $texts->get('admin.member_row', [
                    'name' => $nameWithBadge,
                    'part' => $partLabel,
                    'status' => $statusText,
                ]);
            }

            $buttonLabel = ($botBlocked?->listNamePrefix($member) ?? '') . $roles->displayNameWithBadge($member);
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    text: $buttonLabel,
                    callback_data: 'bl:p:' . (int) $member['id'],
                ),
            );
        }

        $keyboard = InlineMenuHelper::appendPaginationAndFooter(
            $keyboard,
            $texts,
            $page,
            $total,
            'bl:pg:' . $filter . ':',
            'bl:menu',
        );

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $ownerTelegramId,
            implode("\n", $lines),
            $keyboard,
            $chatId ?? $bot->chatId() ?? $ownerTelegramId,
        );
    }

    public static function sendMemberActions(
        Nutgram $bot,
        TextRepository $texts,
        UserRepository $users,
        InteractiveMenuService $interactiveMenus,
        int $ownerTelegramId,
        int $targetId,
        ?int $chatId = null,
        ?BotBlockedPresenter $botBlocked = null,
    ): void {
        $target = $users->findById($targetId);
        if ($target === null) {
            $bot->sendMessage($texts->get('errors.generic'));

            return;
        }

        $status = (string) ($target['status'] ?? '');
        $statusText = $status === UserStatus::BLOCKED
            ? $texts->get('admin.member_status_blocked')
            : $texts->get('admin.member_status_active');

        $profile = TelegramHtml::profileBlock(
            $texts->get('registration.profile_label'),
            $texts->get('registration.telegram_id_label'),
            (int) $target['telegram_id'],
            (string) $target['display_name'],
            isset($target['telegram_username']) ? (string) $target['telegram_username'] : null,
        );

        $botBlockedLine = $botBlocked?->memberCardLine($target) ?? '';
        if (VoicePartRules::isConductor($target)) {
            $text = $texts->get('admin.member_card_leader', [
                'name' => TelegramHtml::memberNameLink($target),
                'profile_line' => $profile['profile_line'],
                'telegram_id_line' => $profile['telegram_id_line'],
                'bot_blocked_line' => $botBlockedLine,
                'status' => TelegramHtml::escape($statusText),
            ]);
        } else {
            $partCode = (string) ($target['voice_part'] ?? '');
            $partLabel = $partCode !== '' ? $texts->get('parts.' . $partCode) : '—';
            $text = $texts->get('admin.member_card', [
                'name' => TelegramHtml::memberNameLink($target),
                'part' => TelegramHtml::escape($partLabel),
                'profile_line' => $profile['profile_line'],
                'telegram_id_line' => $profile['telegram_id_line'],
                'bot_blocked_line' => $botBlockedLine,
                'status' => TelegramHtml::escape($statusText),
            ]);
        }

        $keyboard = InlineKeyboardMarkup::make();
        if ($status === UserStatus::ACTIVE) {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    text: $texts->get('buttons.exclude_member'),
                    callback_data: 'bl:x:' . $targetId,
                ),
            );
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    text: $texts->get('buttons.block'),
                    callback_data: 'bl:b:' . $targetId,
                ),
            );
        } elseif ($status === UserStatus::BLOCKED) {
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    text: $texts->get('buttons.unblock'),
                    callback_data: 'bl:u:' . $targetId,
                ),
            );
        }

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $texts, 'bl:menu');

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $ownerTelegramId,
            $text,
            $keyboard,
            $chatId ?? $bot->chatId() ?? $ownerTelegramId,
            ParseMode::HTML,
        );
    }

    public static function sendExcludedList(
        Nutgram $bot,
        TextRepository $texts,
        Config $config,
        UserRepository $users,
        InteractiveMenuService $interactiveMenus,
        int $ownerTelegramId,
        int $page = 0,
        ?int $chatId = null,
    ): void {
        $all = $users->listExcludedMembers();
        $members = InlineMenuHelper::pageSlice($all, $page);
        $total = count($all);

        if ($total === 0) {
            $bot->sendMessage($texts->get('admin.members_excluded_empty'));

            return;
        }

        $lines = [$texts->get('admin.members_excluded_header')];
        $keyboard = InlineKeyboardMarkup::make();

        foreach ($members as $member) {
            $date = self::formatStoredDate($config, (string) ($member['excluded_at'] ?? ''));
            $lines[] = $texts->get('admin.members_excluded_row', [
                'name' => (string) $member['display_name'],
                'date' => $date !== '' ? $date : '—',
            ]);
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    text: (string) $member['display_name'],
                    callback_data: 'bl:exp:' . (int) $member['id'],
                ),
            );
        }

        $keyboard = InlineMenuHelper::appendPaginationAndFooter(
            $keyboard,
            $texts,
            $page,
            $total,
            'bl:expg:',
            'bl:menu',
        );

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $ownerTelegramId,
            implode("\n", $lines),
            $keyboard,
            $chatId ?? $bot->chatId() ?? $ownerTelegramId,
        );
    }

    public static function sendBlockedList(
        Nutgram $bot,
        TextRepository $texts,
        UserRepository $users,
        InteractiveMenuService $interactiveMenus,
        BotBlockedPresenter $botBlocked,
        int $ownerTelegramId,
        int $page = 0,
        ?int $chatId = null,
    ): void {
        $all = $users->listBlockedMembersForAdmin();
        $members = InlineMenuHelper::pageSlice($all, $page);
        $total = count($all);

        if ($total === 0) {
            $bot->sendMessage($texts->get('admin.members_blocked_empty'));

            return;
        }

        $lines = [$texts->get('admin.members_blocked_header')];
        $keyboard = InlineKeyboardMarkup::make();

        foreach ($members as $member) {
            $prefix = $botBlocked->listNamePrefix($member);
            $lines[] = $texts->get('admin.members_blocked_row', [
                'name' => $prefix . (string) $member['display_name'],
            ]);
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make(
                    text: $prefix . (string) $member['display_name'],
                    callback_data: 'bl:p:' . (int) $member['id'],
                ),
            );
        }

        $keyboard = InlineMenuHelper::appendPaginationAndFooter(
            $keyboard,
            $texts,
            $page,
            $total,
            'bl:blkpg:',
            'bl:menu',
        );

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $ownerTelegramId,
            implode("\n", $lines),
            $keyboard,
            $chatId ?? $bot->chatId() ?? $ownerTelegramId,
        );
    }

    public static function sendExcludedMemberActions(
        Nutgram $bot,
        TextRepository $texts,
        Config $config,
        UserRepository $users,
        InteractiveMenuService $interactiveMenus,
        int $ownerTelegramId,
        int $targetId,
        ?int $chatId = null,
    ): void {
        $target = $users->findById($targetId);
        if ($target === null || ($target['status'] ?? '') !== UserStatus::EXCLUDED) {
            $bot->sendMessage($texts->get('errors.generic'));

            return;
        }

        $date = self::formatStoredDate($config, (string) ($target['excluded_at'] ?? ''));
        $profile = TelegramHtml::profileBlock(
            $texts->get('registration.profile_label'),
            $texts->get('registration.telegram_id_label'),
            (int) $target['telegram_id'],
            (string) $target['display_name'],
            isset($target['telegram_username']) ? (string) $target['telegram_username'] : null,
        );

        $text = $texts->get('admin.member_card_excluded', [
            'name' => TelegramHtml::memberNameLink($target),
            'profile_line' => $profile['profile_line'],
            'telegram_id_line' => $profile['telegram_id_line'],
            'excluded_date' => TelegramHtml::escape($date !== '' ? $date : '—'),
        ]);

        $keyboard = InlineKeyboardMarkup::make()
            ->addRow(
                InlineKeyboardButton::make(
                    text: $texts->get('buttons.restore_member'),
                    callback_data: 'bl:xr:' . $targetId,
                ),
            )
            ->addRow(
                InlineKeyboardButton::make(
                    text: $texts->get('buttons.purge_member'),
                    callback_data: 'bl:pd:' . $targetId,
                ),
            );

        $keyboard = InlineMenuHelper::appendFooter($keyboard, $texts, 'bl:exl:0');

        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $ownerTelegramId,
            $text,
            $keyboard,
            $chatId ?? $bot->chatId() ?? $ownerTelegramId,
            ParseMode::HTML,
        );
    }

    public static function handleCallback(
        Nutgram $bot,
        TextRepository $texts,
        Config $config,
        UserRepository $users,
        AccessControl $access,
        MemberBlockService $blocks,
        MemberExclusionService $exclusions,
        UserActionRepository $userActions,
        InteractiveMenuService $interactiveMenus,
        string $data,
        int $actorTelegramId,
        ?BotBlockedPresenter $botBlocked = null,
    ): bool {
        if (!str_starts_with($data, 'bl:')) {
            return false;
        }

        $actor = $users->findByTelegramId($actorTelegramId);
        if ($actor === null || !$access->hasConductorPrivileges($actor)) {
            $bot->answerCallbackQuery(text: $texts->get('admin.only_conductor_or_owner'), show_alert: true);

            return true;
        }

        if ($data === 'bl:menu') {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::openFilterUi($bot, $texts, $access, $actor, $interactiveMenus, $botBlocked);

            return true;
        }

        if (preg_match('/^bl:pg:(.+):(\d+)$/', $data, $m) === 1) {
            $filter = $m[1];
            if ($filter !== 'all' && !VoicePart::isValid($filter)) {
                $bot->answerCallbackQuery();

                return true;
            }

            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::sendMemberList(
                $bot,
                $texts,
                $users,
                $interactiveMenus,
                $actorTelegramId,
                $filter,
                (int) $m[2],
                null,
                $botBlocked,
            );

            return true;
        }

        if (preg_match('/^bl:f:(.+)$/', $data, $m) === 1) {
            $filter = $m[1];
            if ($filter !== 'all' && !VoicePart::isValid($filter)) {
                $bot->answerCallbackQuery();

                return true;
            }

            $bot->answerCallbackQuery();
            self::sendMemberList($bot, $texts, $users, $interactiveMenus, $actorTelegramId, $filter, 0, null, $botBlocked);

            return true;
        }

        if (preg_match('/^bl:exl:(\d+)$/', $data, $m) === 1) {
            $bot->answerCallbackQuery();
            self::sendExcludedList(
                $bot,
                $texts,
                $config,
                $users,
                $interactiveMenus,
                $actorTelegramId,
                (int) $m[1],
            );

            return true;
        }

        if (preg_match('/^bl:expg:(\d+)$/', $data, $m) === 1) {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::sendExcludedList(
                $bot,
                $texts,
                $config,
                $users,
                $interactiveMenus,
                $actorTelegramId,
                (int) $m[1],
            );

            return true;
        }

        if (preg_match('/^bl:blk:(\d+)$/', $data, $m) === 1) {
            $bot->answerCallbackQuery();
            self::sendBlockedList(
                $bot,
                $texts,
                $users,
                $interactiveMenus,
                $botBlocked ?? new BotBlockedPresenter($texts, $config),
                $actorTelegramId,
                (int) $m[1],
            );

            return true;
        }

        if (preg_match('/^bl:blkpg:(\d+)$/', $data, $m) === 1) {
            $bot->answerCallbackQuery();
            CallbackUi::clearKeyboard($bot);
            self::sendBlockedList(
                $bot,
                $texts,
                $users,
                $interactiveMenus,
                $botBlocked ?? new BotBlockedPresenter($texts, $config),
                $actorTelegramId,
                (int) $m[1],
            );

            return true;
        }

        if (preg_match('/^bl:exp:(\d+)$/', $data, $m) === 1) {
            $bot->answerCallbackQuery();
            self::sendExcludedMemberActions(
                $bot,
                $texts,
                $config,
                $users,
                $interactiveMenus,
                $actorTelegramId,
                (int) $m[1],
            );

            return true;
        }

        if (preg_match('/^bl:x:(\d+)$/', $data, $m) === 1) {
            $targetId = (int) $m[1];
            $target = $users->findById($targetId);
            if ($target === null || !$exclusions->canExclude($target, $actor)) {
                $bot->answerCallbackQuery(text: $texts->get('errors.generic'), show_alert: true);

                return true;
            }

            $bot->answerCallbackQuery();
            $keyboard = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make(
                    text: $texts->get('buttons.yes_exclude'),
                    callback_data: 'bl:xc:' . $targetId,
                ),
                InlineKeyboardButton::make(
                    text: $texts->get('buttons.cancel'),
                    callback_data: 'bl:p:' . $targetId,
                ),
            );
            $keyboard = InlineMenuHelper::appendFooter($keyboard, $texts, 'bl:p:' . $targetId);
            InlineMenuHelper::sendInteractiveMenu(
                $bot,
                $interactiveMenus,
                $actorTelegramId,
                $texts->get('admin.member_exclude_confirm', ['name' => (string) $target['display_name']]),
                $keyboard,
            );

            return true;
        }

        if (preg_match('/^bl:xc:(\d+)$/', $data, $m) === 1) {
            $targetId = (int) $m[1];

            try {
                $exclusions->exclude((int) $actor['id'], $targetId);
            } catch (\InvalidArgumentException) {
                $bot->answerCallbackQuery(text: $texts->get('errors.generic'), show_alert: true);

                return true;
            }

            $target = $users->findById($targetId);
            $bot->answerCallbackQuery();
            $bot->sendMessage($texts->get('admin.member_excluded_ok', [
                'name' => (string) ($target['display_name'] ?? ''),
            ]));
            self::openFilterUi($bot, $texts, $access, $actor, $interactiveMenus, $botBlocked);

            return true;
        }

        if (preg_match('/^bl:xr:(\d+)$/', $data, $m) === 1) {
            $targetId = (int) $m[1];

            try {
                $exclusions->restore((int) $actor['id'], $targetId);
            } catch (\InvalidArgumentException) {
                $bot->answerCallbackQuery(text: $texts->get('errors.generic'), show_alert: true);

                return true;
            }

            $target = $users->findById($targetId);
            $bot->answerCallbackQuery();
            $bot->sendMessage($texts->get('admin.member_restored_ok', [
                'name' => (string) ($target['display_name'] ?? ''),
            ]));
            if ($target !== null) {
                $bot->sendMessage(
                    text: $texts->get('admin.member_restored_user', ['name' => (string) $target['display_name']]),
                    chat_id: (int) $target['telegram_id'],
                    reply_markup: MenuKeyboard::forUser($texts, $target),
                );
            }
            self::sendExcludedList($bot, $texts, $config, $users, $interactiveMenus, $actorTelegramId, 0);

            return true;
        }

        if (preg_match('/^bl:pd:(\d+)$/', $data, $m) === 1) {
            $targetId = (int) $m[1];
            $target = $users->findById($targetId);
            if ($target === null || !$exclusions->canPurge($target, $actor)) {
                $bot->answerCallbackQuery(text: $texts->get('errors.generic'), show_alert: true);

                return true;
            }

            $bot->answerCallbackQuery();
            $keyboard = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make(
                    text: $texts->get('buttons.purge_confirm'),
                    callback_data: 'bl:pdf:' . $targetId,
                ),
                InlineKeyboardButton::make(
                    text: $texts->get('buttons.cancel'),
                    callback_data: 'bl:exp:' . $targetId,
                ),
            );
            $keyboard = InlineMenuHelper::appendFooter($keyboard, $texts, 'bl:exp:' . $targetId);
            InlineMenuHelper::sendInteractiveMenu(
                $bot,
                $interactiveMenus,
                $actorTelegramId,
                $texts->get('admin.member_purge_confirm_1', ['name' => (string) $target['display_name']]),
                $keyboard,
            );

            return true;
        }

        if (preg_match('/^bl:pdf:(\d+)$/', $data, $m) === 1) {
            $targetId = (int) $m[1];
            $target = $users->findById($targetId);
            if ($target === null || !$exclusions->canPurge($target, $actor)) {
                $bot->answerCallbackQuery(text: $texts->get('errors.generic'), show_alert: true);

                return true;
            }

            $bot->answerCallbackQuery();
            $keyboard = InlineKeyboardMarkup::make()->addRow(
                InlineKeyboardButton::make(
                    text: $texts->get('buttons.purge_forever'),
                    callback_data: 'bl:pdgo:' . $targetId,
                ),
                InlineKeyboardButton::make(
                    text: $texts->get('buttons.cancel'),
                    callback_data: 'bl:exp:' . $targetId,
                ),
            );
            $keyboard = InlineMenuHelper::appendFooter($keyboard, $texts, 'bl:exp:' . $targetId);
            InlineMenuHelper::sendInteractiveMenu(
                $bot,
                $interactiveMenus,
                $actorTelegramId,
                $texts->get('admin.member_purge_confirm_2', ['name' => (string) $target['display_name']]),
                $keyboard,
            );

            return true;
        }

        if (preg_match('/^bl:pdgo:(\d+)$/', $data, $m) === 1) {
            $targetId = (int) $m[1];

            try {
                $purged = $exclusions->purgeExcluded((int) $actor['id'], $targetId);
            } catch (\InvalidArgumentException) {
                $bot->answerCallbackQuery(text: $texts->get('errors.generic'), show_alert: true);

                return true;
            }

            $userActions->add(
                $actorTelegramId,
                'admin',
                $texts->get('admin.member_purged_log', [
                    'name' => $purged['display_name'],
                    'telegram_id' => (string) $purged['telegram_id'],
                ]),
            );

            $bot->answerCallbackQuery();
            $bot->sendMessage($texts->get('admin.member_purged_ok', [
                'name' => $purged['display_name'],
            ]));
            self::sendExcludedList($bot, $texts, $config, $users, $interactiveMenus, $actorTelegramId, 0);

            return true;
        }

        if (preg_match('/^bl:p:(\d+)$/', $data, $m) === 1) {
            $bot->answerCallbackQuery();
            self::sendMemberActions($bot, $texts, $users, $interactiveMenus, $actorTelegramId, (int) $m[1], null, $botBlocked);

            return true;
        }

        if (preg_match('/^bl:b:(\d+)$/', $data, $m) === 1) {
            $targetId = (int) $m[1];

            try {
                $blocks->blockManual((int) $actor['id'], $targetId);
            } catch (\InvalidArgumentException) {
                $bot->answerCallbackQuery(text: $texts->get('errors.generic'), show_alert: true);

                return true;
            }

            $target = $users->findById($targetId);
            $bot->answerCallbackQuery();
            $bot->sendMessage($texts->get('admin.member_blocked_ok', [
                'name' => (string) ($target['display_name'] ?? ''),
            ]));

            if ($target !== null) {
                $bot->sendMessage(
                    text: $texts->get('registration.blocked'),
                    chat_id: (int) $target['telegram_id'],
                );
            }

            self::sendMemberActions($bot, $texts, $users, $interactiveMenus, $actorTelegramId, $targetId);

            return true;
        }

        if (preg_match('/^bl:u:(\d+)$/', $data, $m) === 1) {
            $targetId = (int) $m[1];

            try {
                $blocks->unblockManual((int) $actor['id'], $targetId);
            } catch (\InvalidArgumentException) {
                $bot->answerCallbackQuery(text: $texts->get('errors.generic'), show_alert: true);

                return true;
            }

            $target = $users->findById($targetId);
            $bot->answerCallbackQuery();
            $bot->sendMessage($texts->get('admin.member_unblocked_ok', [
                'name' => (string) ($target['display_name'] ?? ''),
            ]));

            if ($target !== null) {
                $target = $users->findById($targetId) ?? $target;
                $bot->sendMessage(
                    text: $texts->get('admin.member_unblocked_user', ['name' => (string) $target['display_name']]),
                    chat_id: (int) $target['telegram_id'],
                    reply_markup: MenuKeyboard::forUser($texts, $target),
                );
            }

            self::sendMemberActions($bot, $texts, $users, $interactiveMenus, $actorTelegramId, $targetId);

            return true;
        }

        return false;
    }

    private static function formatStoredDate(Config $config, string $stored): string
    {
        $stored = trim($stored);
        if ($stored === '') {
            return '';
        }

        try {
            $dt = new \DateTimeImmutable($stored, new \DateTimeZone('UTC'));

            return $dt->setTimezone(new \DateTimeZone($config->timezone))->format('d.m.Y');
        } catch (\Throwable) {
            return $stored;
        }
    }
}
