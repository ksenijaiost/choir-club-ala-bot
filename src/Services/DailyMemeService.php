<?php

declare(strict_types=1);

namespace App\Services;

use App\Clock;
use App\Config;
use App\Domain\MemeSituation;
use App\Repositories\MemeRepository;
use App\Repositories\UserDailyMemeRepository;
use App\Repositories\UserDailyMemeViewRepository;
use App\Repositories\UserRepository;
use App\Telegram\MemeMediaOutbound;
use App\Text\TextRepository;

final class DailyMemeService
{
    public function __construct(
        private readonly Config $config,
        private readonly MemeRepository $memes,
        private readonly UserDailyMemeRepository $daily,
        private readonly MemeMediaOutbound $media,
        private readonly TextRepository $texts,
        private readonly MemeDaySettingsService $memeDaySettings,
        private readonly ?UserDailyMemeViewRepository $views = null,
        private readonly ?AchievementService $achievements = null,
        private readonly ?UserRepository $users = null,
    ) {
    }

    /**
     * @return 'sent'|'empty'|'error'|'disabled'
     */
    public function deliver(int $chatId, int $userId): string
    {
        if (!$this->memeDaySettings->isEnabled()) {
            return 'disabled';
        }

        $today = $this->todayIso();
        $assignment = $this->daily->find($userId, $today);
        $hadToday = $assignment !== null;
        $meme = null;

        if ($assignment !== null) {
            $meme = $this->memes->findById((int) $assignment['meme_id']);
        }

        if ($meme === null) {
            $meme = $this->memes->pickRandom(MemeSituation::DAILY);
            if ($meme === null) {
                return 'empty';
            }
            $this->daily->upsert($userId, $today, (int) $meme['id']);
        }

        $caption = $hadToday
            ? $this->texts->get('daily_meme.repeat_caption')
            : null;

        try {
            $this->sendMedia($chatId, $meme, $caption);
        } catch (\Throwable) {
            return 'error';
        }

        $this->recordViewAndMaybeAward($userId);

        return 'sent';
    }

    private function recordViewAndMaybeAward(int $userId): void
    {
        if ($this->views === null) {
            return;
        }

        $this->views->record($userId, $this->todayIso());
        if ($this->achievements === null || $this->users === null) {
            return;
        }

        $user = $this->users->findById($userId);
        if ($user === null) {
            return;
        }

        $this->achievements->onDailyMemeViewed($user, $this->config);
    }

    public function disabledReplyText(): string
    {
        return $this->memeDaySettings->getDisabledText();
    }

    /**
     * @param array<string, mixed> $meme
     */
    private function sendMedia(int $chatId, array $meme, ?string $caption): void
    {
        $fileId = (string) $meme['file_id'];
        if (($meme['media_type'] ?? '') === 'animation') {
            $this->media->sendAnimation($chatId, $fileId, $caption);
        } else {
            $this->media->sendPhoto($chatId, $fileId, $caption);
        }
    }

    private function todayIso(): string
    {
        return Clock::now($this->config)->format('Y-m-d');
    }
}