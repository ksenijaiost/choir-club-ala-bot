<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;
use App\Text\TextRepository;

final class BotBlockedPresenter
{
    public function __construct(
        private readonly TextRepository $texts,
        private readonly Config $config,
    ) {
    }

    /**
     * @param array<string, mixed> $user
     */
    public function listNamePrefix(array $user): string
    {
        return $this->isMarked($user) ? '⛔ ' : '';
    }

    /**
     * @param array<string, mixed> $user
     */
    public function memberCardLine(array $user): string
    {
        if (!$this->isMarked($user)) {
            return '';
        }

        return $this->texts->get('admin.member_bot_blocked_line', [
            'date' => $this->formatDate((string) $user['bot_blocked_at']),
        ]) . "\n";
    }

    /**
     * @param array<string, mixed> $user
     */
    private function isMarked(array $user): bool
    {
        $at = $user['bot_blocked_at'] ?? null;

        return $at !== null && trim((string) $at) !== '';
    }

    private function formatDate(string $stored): string
    {
        try {
            $dt = new \DateTimeImmutable($stored, new \DateTimeZone('UTC'));
            $local = $dt->setTimezone(new \DateTimeZone($this->config->timezone));

            return $local->format('d.m.Y');
        } catch (\Throwable) {
            return $stored;
        }
    }
}