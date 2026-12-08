<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\VoicePart;
use App\Telegram\InlineMenuHelper;
use App\Text\TextRepository;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;

final class VoicePartMultiKeyboard
{
    public function __construct(private readonly TextRepository $texts)
    {
    }

    /**
     * @param list<string> $selected
     */
    public function build(string $togglePrefix, string $doneCallback, ?string $backCallback, array $selected): InlineKeyboardMarkup
    {
        $selectedMap = array_fill_keys($selected, true);
        $keyboard = InlineKeyboardMarkup::make();
        $row = [];

        foreach (VoicePart::CODES as $code) {
            $label = $this->texts->get('parts.' . $code);
            if (isset($selectedMap[$code])) {
                $label = '✅ ' . $label;
            }
            $row[] = InlineKeyboardButton::make($label, callback_data: $togglePrefix . $code);
            if (count($row) === 2) {
                $keyboard = $keyboard->addRow(...$row);
                $row = [];
            }
        }

        if ($row !== []) {
            $keyboard = $keyboard->addRow(...$row);
        }

        $doneLabel = $this->texts->get('participant_lists.parts_show');
        if ($selected === []) {
            $doneLabel .= ' ⚠';
        }
        $keyboard = $keyboard->addRow(
            InlineKeyboardButton::make($doneLabel, callback_data: $doneCallback),
        );

        return InlineMenuHelper::appendFooter($keyboard, $this->texts, $backCallback);
    }
}