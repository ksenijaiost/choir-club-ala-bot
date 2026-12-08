<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Domain\MemeSituation;
use App\Domain\StreakMilestones;
use App\Repositories\UserRepository;
use App\Services\AccessControl;
use App\Telegram\CallbackUi;
use App\Telegram\InlineMenuHelper;
use App\Telegram\InteractiveMenuService;
use App\Text\TextRepository;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class AboutBotHandler
{
    private const HOME = 'ab:home';

    /**
     * @param array<string, mixed> $user
     */
    public static function openHome(
        Nutgram $bot,
        TextRepository $texts,
        AccessControl $access,
        array $user,
        InteractiveMenuService $interactiveMenus,
    ): void {
        self::sendSectionPicker($bot, $texts, $access, $user, $interactiveMenus);
    }

    public static function handleCallback(
        Nutgram $bot,
        TextRepository $texts,
        AccessControl $access,
        UserRepository $users,
        InteractiveMenuService $interactiveMenus,
        string $data,
        int $actorTelegramId,
    ): void {
        $actor = $users->findByTelegramId($actorTelegramId);
        if ($actor === null) {
            $bot->answerCallbackQuery();

            return;
        }

        $bot->answerCallbackQuery();

        if ($data === self::HOME) {
            self::editSectionPicker($bot, $texts, $access, $actor, $interactiveMenus, $actorTelegramId);

            return;
        }

        if (!str_starts_with($data, 'ab:sec:')) {
            return;
        }

        $sectionId = substr($data, strlen('ab:sec:'));
        if (!in_array($sectionId, self::visibleSectionIds($access, $actor), true)) {
            return;
        }

        $keyboard = InlineMenuHelper::appendFooter(
            InlineKeyboardMarkup::make(),
            $texts,
            self::HOME,
        );

        CallbackUi::editCurrentMessage(
            $bot,
            self::sectionText($texts, $sectionId),
            $keyboard,
            $interactiveMenus,
            $actorTelegramId,
        );
    }

    /**
     * @param array<string, mixed> $user
     *
     * @return list<string>
     */
    public static function visibleSectionIds(AccessControl $access, array $user): array
    {
        $ids = ['member'];

        if ($access->hasAdminStaffMenu($user)) {
            $ids[] = 'staff';
        }

        if ($access->hasConductorPrivileges($user)) {
            $ids[] = 'conductor';
        }

        if ($access->isOwner($user)) {
            $ids[] = 'owner';
        }

        return $ids;
    }

    public static function sectionText(TextRepository $texts, string $sectionId): string
    {
        $ctx = self::menuPlaceholders($texts);

        return match ($sectionId) {
            'member' => $texts->get('about.member_body', $ctx),
            'staff' => $texts->get('about.staff_body', $ctx),
            'conductor' => $texts->get('about.conductor_body', $ctx),
            'owner' => $texts->get('about.owner_body', $ctx),
            default => '',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function menuPlaceholders(TextRepository $texts): array
    {
        return [
            'cmd_start' => $texts->get('commands.start'),
            'cmd_song' => $texts->get('commands.song'),
            'cmd_recordings' => $texts->get('commands.recordings'),
            'cmd_profile' => $texts->get('commands.profile'),
            'cmd_about' => $texts->get('commands.about'),
            'cmd_programs' => $texts->get('commands.programs'),
            'cmd_programs_edit' => $texts->get('commands.programs_edit'),
            'cmd_stats' => $texts->get('commands.stats'),
            'cmd_rsvp' => $texts->get('commands.rsvp'),
            'btn_rsvp' => $texts->get('rsvp.open_button'),
            'btn_schedule' => $texts->get('menu.schedule'),
            'btn_wont_come' => $texts->get('menu.wont_come'),
            'btn_find_song' => $texts->get('menu.find_song'),
            'btn_my_recordings' => $texts->get('menu.my_recordings'),
            'btn_member_programs' => $texts->get('menu.member_programs'),
            'btn_my_profile' => $texts->get('menu.my_profile'),
            'btn_payment' => $texts->get('menu.payment'),
            'btn_pay_later' => $texts->get('buttons.pay_later'),
            'btn_admin_schedule' => $texts->get('menu.admin_schedule'),
            'btn_admin_materials' => $texts->get('menu.admin_materials'),
            'btn_admin_attendance' => $texts->get('menu.admin_attendance'),
            'btn_admin_payment' => $texts->get('menu.admin_payment'),
            'btn_payment_reminder_texts' => $texts->get('payment.reminder_texts_button'),
            'btn_admin_member_payments' => $texts->get('payment.admin_member_payments_button'),
            'btn_admin_month_edit' => $texts->get('payment.admin_month_edit_button'),
            'btn_admin_paid_through' => $texts->get('payment.admin_paid_through_button'),
            'btn_confirm_payment' => $texts->get('buttons.confirm_payment'),
            'btn_admin_history' => $texts->get('menu.admin_history'),
            'btn_admin_helpers' => $texts->get('menu.admin_helpers'),
            'btn_admin_members' => $texts->get('menu.admin_members'),
            'btn_assign_conductor' => $texts->get('menu.assign_conductor'),
            'btn_admin_chat' => $texts->get('menu.admin_chat'),
            'btn_broadcast' => $texts->get('menu.broadcast'),
            'btn_broadcasts_list' => $texts->get('menu.broadcasts_list'),
            'btn_programs' => $texts->get('menu.programs'),
            'btn_programs_edit' => $texts->get('menu.programs'),
            'btn_broadcast_read' => $texts->get('broadcast.button_read'),
            'btn_broadcast_custom' => $texts->get('broadcast.button_custom'),
            'broadcast_about_formatting' => $texts->get('broadcast.about_formatting'),
            'broadcast_about_delivery' => $texts->get('broadcast.about_delivery'),
            'btn_my_recordings_pick' => $texts->get('programs.hub_pick_button'),
            'programs_card_button_notes' => $texts->get('programs.member_card_button_notes'),
            'programs_card_button_recordings' => $texts->get('programs.member_card_button_recordings'),
            'programs_card_button_about' => $texts->get('programs.member_card_button_about'),
            'btn_my_recordings_all' => $texts->get('programs.hub_all_button'),
            'btn_my_recordings_program_send_all' => $texts->get('programs.member_send_all_button'),
            'programs_notify_button' => $texts->get('programs.button_open_recordings'),
            'recording_link_suffix' => $texts->get('admin_chat.recording_link_suffix'),
            'phrase_materials_notifications' => $texts->get('materials.notifications_sent', ['count' => 'N']),
            'streak_freeze' => $texts->get('streak.about_freeze'),
            'streak_milestones_list' => self::formatStreakMilestonesList($texts),
            'achievements_secret_about' => $texts->get('achievements.secret.about_teaser'),
            'part_battle_about_member' => $texts->get('part_battle.about_member', [
                'btn_my_profile' => $texts->get('menu.my_profile'),
            ]),
            'part_battle_about_admin' => $texts->get('part_battle.about_admin', [
                'btn_part_battle' => $texts->get('attendance.part_battle_button'),
            ]),
            'btn_part_battle' => $texts->get('attendance.part_battle_button'),
            'wrapped_about_member' => $texts->get('wrapped.about_member', [
                'btn_my_summary' => $texts->get('wrapped.my_summary_button'),
                'btn_my_profile' => $texts->get('menu.my_profile'),
            ]),
            'wrapped_about_admin' => $texts->get('wrapped.about_admin', [
                'btn_season_wrapped' => $texts->get('wrapped.season_button'),
            ]),
            'memes_about_admin' => $texts->get('memes.about_admin', [
                'btn_memes' => $texts->get('menu.memes'),
                'cmd_memes' => $texts->get('commands.memes'),
                'meme_situations_list' => self::formatMemeSituationsList($texts),
            ]),
            'btn_memes' => $texts->get('menu.memes'),
            'btn_daily_meme' => $texts->get('menu.daily_meme'),
            'cmd_memday' => $texts->get('commands.memday'),
            'daily_about_member' => $texts->get('memes.daily_about_member', [
                'btn_daily_meme' => $texts->get('menu.daily_meme'),
                'cmd_memday' => $texts->get('commands.memday'),
            ]),
            'intro_about_member' => $texts->get('memes.intro_about_member', [
                'btn_my_profile' => $texts->get('menu.my_profile'),
                'btn_our_choir' => $texts->get('menu.our_choir'),
                'btn_daily_intro' => $texts->get('choir.button_intro'),
                'cmd_intro' => $texts->get('commands.intro'),
                'cmd_choir' => $texts->get('commands.choir'),
            ]),
            'choir_about_admin' => $texts->get('about.choir_admin', [
                'btn_our_choir' => $texts->get('menu.our_choir'),
                'cmd_choirinfo' => $texts->get('commands.choirinfo'),
            ]),
            'lists_about_admin' => $texts->get('memes.lists_about_admin', [
                'btn_participant_lists' => $texts->get('menu.participant_lists'),
                'cmd_lists' => $texts->get('commands.lists'),
            ]),
            'daily_about_admin' => $texts->get('memes.daily_about_admin'),
            'cmd_memeday_settings' => $texts->get('commands.memeday_settings'),
            'about_members_exclusion' => $texts->get('about.members_exclusion_admin', [
                'btn_admin_members' => $texts->get('menu.admin_members'),
                'btn_exclude_member' => $texts->get('buttons.exclude_member'),
                'btn_restore_member' => $texts->get('buttons.restore_member'),
                'btn_purge_member' => $texts->get('buttons.purge_member'),
                'btn_members_excluded_list' => $texts->get('admin.members_excluded_list_button'),
            ]),
        ];
    }

    public static function formatMemeSituationsList(TextRepository $texts): string
    {
        $lines = [];
        foreach (MemeSituation::situational() as $code) {
            $lines[] = $texts->get('memes.situations.' . $code);
        }

        return implode("\n", $lines);
    }

    public static function formatStreakMilestonesList(TextRepository $texts): string
    {
        $lines = [];
        foreach (StreakMilestones::all() as $milestone) {
            $lines[] = $milestone . ' — '
                . $texts->get(StreakMilestones::badgeKey($milestone)) . ' '
                . $texts->get(StreakMilestones::textKey($milestone));
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function sendSectionPicker(
        Nutgram $bot,
        TextRepository $texts,
        AccessControl $access,
        array $user,
        InteractiveMenuService $interactiveMenus,
    ): void {
        $sections = self::visibleSectionIds($access, $user);
        $ownerTelegramId = (int) ($user['telegram_id'] ?? $bot->userId() ?? 0);

        if (count($sections) === 1) {
            $keyboard = InlineMenuHelper::appendFooter(InlineKeyboardMarkup::make(), $texts);
            InlineMenuHelper::sendInteractiveMenu(
                $bot,
                $interactiveMenus,
                $ownerTelegramId,
                self::sectionText($texts, $sections[0]),
                $keyboard,
            );

            return;
        }

        $keyboard = self::buildPickerKeyboard($texts, $sections);
        InlineMenuHelper::sendInteractiveMenu(
            $bot,
            $interactiveMenus,
            $ownerTelegramId,
            $texts->get('about.pick_section'),
            $keyboard,
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    private static function editSectionPicker(
        Nutgram $bot,
        TextRepository $texts,
        AccessControl $access,
        array $user,
        InteractiveMenuService $interactiveMenus,
        int $ownerTelegramId,
    ): void {
        $sections = self::visibleSectionIds($access, $user);
        CallbackUi::editCurrentMessage(
            $bot,
            $texts->get('about.pick_section'),
            self::buildPickerKeyboard($texts, $sections),
            $interactiveMenus,
            $ownerTelegramId,
        );
    }

    /**
     * @param list<string> $sections
     */
    private static function buildPickerKeyboard(TextRepository $texts, array $sections): InlineKeyboardMarkup
    {
        $keyboard = InlineKeyboardMarkup::make();
        foreach ($sections as $sectionId) {
            $label = match ($sectionId) {
                'member' => $texts->get('about.section_member'),
                'staff' => $texts->get('about.section_staff'),
                'conductor' => $texts->get('about.section_conductor'),
                'owner' => $texts->get('about.section_owner'),
                default => $sectionId,
            };
            $keyboard = $keyboard->addRow(
                InlineKeyboardButton::make($label, callback_data: 'ab:sec:' . $sectionId),
            );
        }

        return InlineMenuHelper::appendFooter($keyboard, $texts);
    }
}