<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\BotSettingsRepository;
use App\Text\TextRepository;

final class MemeDaySettingsService
{
    public const KEY_ENABLED = 'meme_day_enabled';

    public const KEY_DISABLED_TEXT = 'meme_day_disabled_text';

    public const MAX_DISABLED_TEXT_LENGTH = 1000;

    public function __construct(
        private readonly BotSettingsRepository $settings,
        private readonly TextRepository $texts,
    ) {
    }

    public function isEnabled(): bool
    {
        $raw = $this->settings->get(self::KEY_ENABLED);

        return $raw === '1';
    }

    public function setEnabled(bool $enabled): void
    {
        $this->settings->set(self::KEY_ENABLED, $enabled ? '1' : '0');
    }

    public function getDisabledText(): string
    {
        $raw = $this->settings->get(self::KEY_DISABLED_TEXT);
        if ($raw === null || trim($raw) === '') {
            return $this->defaultDisabledText();
        }

        return $raw;
    }

    public function setDisabledText(string $text): void
    {
        $this->settings->set(self::KEY_DISABLED_TEXT, trim($text));
    }

    public function resetDisabledText(): void
    {
        $this->settings->delete(self::KEY_DISABLED_TEXT);
    }

    public function defaultDisabledText(): string
    {
        return $this->texts->get('daily_meme.disabled_default');
    }
}