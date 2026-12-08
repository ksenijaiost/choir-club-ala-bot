<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\UserStatus;
use App\Telegram\PartKeyboard;
use App\Text\TextRepository;
use SergiX44\Nutgram\Nutgram;

final class ExcludedMemberFlow
{
    /**
     * @param array<string, mixed> $user
     */
    public static function handlesStatus(array $user): bool
    {
        return (string) ($user['status'] ?? '') === UserStatus::EXCLUDED;
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function notifyAndOfferReapply(
        Nutgram $bot,
        TextRepository $texts,
        array $user,
    ): void {
        $bot->sendMessage($texts->get('registration.excluded'));

        if (\App\Handlers\StartHandler::isRegistrationIncomplete($user)) {
            if (trim((string) ($user['display_name'] ?? '')) === '') {
                $bot->sendMessage($texts->get('registration.welcome'));
            } else {
                $bot->sendMessage(
                    text: $texts->get('registration.ask_part'),
                    reply_markup: PartKeyboard::registration($texts),
                );
            }

            return;
        }

        $bot->sendMessage(
            text: $texts->get('registration.excluded_reapply_part'),
            reply_markup: PartKeyboard::registration($texts),
        );
    }
}