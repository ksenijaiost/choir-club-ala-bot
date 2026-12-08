<?php

declare(strict_types=1);

namespace App\Services;

use App\Text\TextRepository;
use App\Telegram\OutboundQuiet;
use App\Telegram\TelegramOutbound;

final class AttendanceConductorNotifier
{
    public function __construct(
        private readonly NotificationRecipientResolver $recipients,
        private readonly TextRepository $texts,
        private readonly TelegramOutbound $outbound,
    ) {
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $rehearsal
     */
    public function forwardDayBeforeReason(array $user, array $rehearsal, string $reason, \DateTimeZone $tz): void
    {
        $conductorTg = $this->recipients->resolveTelegramId();
        if ($conductorTg === null) {
            return;
        }

        $starts = new \DateTimeImmutable((string) $rehearsal['starts_at'], $tz);
        OutboundQuiet::sendMessage(
            $this->outbound,
            $conductorTg,
            $this->texts->get('absence.forward_reason', [
                'name' => (string) ($user['display_name'] ?? ''),
                'rehearsal_date' => ScheduleTime::formatLocalDate($starts, $tz) . ' '
                    . ScheduleTime::formatRehearsalTimeRange($rehearsal, $tz),
                'reason' => $this->displayReason($reason),
            ]),
        );
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $rehearsal
     */
    public function notifyChangedMind(array $user, array $rehearsal, \DateTimeZone $tz): void
    {
        $conductorTg = $this->recipients->resolveTelegramId();
        if ($conductorTg === null) {
            return;
        }

        $starts = new \DateTimeImmutable((string) $rehearsal['starts_at'], $tz);
        OutboundQuiet::sendMessage(
            $this->outbound,
            $conductorTg,
            $this->texts->get('absence.changed_mind', [
                'name' => (string) ($user['display_name'] ?? ''),
                'rehearsal_date' => ScheduleTime::formatLocalDate($starts, $tz) . ' '
                    . ScheduleTime::formatRehearsalTimeRange($rehearsal, $tz),
            ]),
        );
    }

    /**
     * @param array<string, mixed> $user
     */
    public function notifyCheckinChangedToAbsent(array $user, string $reason): void
    {
        $chatId = $this->recipients->resolveOperationalChatId();
        if ($chatId === null) {
            return;
        }

        $partCode = (string) ($user['voice_part'] ?? '');
        $part = $partCode !== '' ? $this->texts->get('parts.' . $partCode) : '—';

        OutboundQuiet::sendMessage(
            $this->outbound,
            $chatId,
            $this->texts->get('checkin.changed_to_absent', [
                'name' => (string) ($user['display_name'] ?? ''),
                'part' => $part,
                'reason' => $this->displayReason($reason),
            ]),
        );
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $rehearsal
     */
    public function notifyPlannedAbsence(array $user, array $rehearsal, string $reason, \DateTimeZone $tz): void
    {
        $conductorTg = $this->recipients->resolveTelegramId();
        if ($conductorTg === null) {
            return;
        }

        $starts = new \DateTimeImmutable((string) $rehearsal['starts_at'], $tz);
        $partCode = (string) ($user['voice_part'] ?? '');
        $part = $partCode !== '' ? $this->texts->get('parts.' . $partCode) : '—';

        OutboundQuiet::sendMessage(
            $this->outbound,
            $conductorTg,
            $this->texts->get('absence.notify_conductor', [
                'name' => (string) ($user['display_name'] ?? ''),
                'part' => $part,
                'rehearsal_date' => ScheduleTime::formatLocalDate($starts, $tz) . ' '
                    . ScheduleTime::formatRehearsalTimeRange($rehearsal, $tz),
                'reason' => $this->displayReason($reason),
            ]),
        );
    }

    private function displayReason(string $reason): string
    {
        $trimmed = trim($reason);
        if ($trimmed === '' || $trimmed === '—') {
            return $this->texts->get('absence.reason_not_given');
        }

        return $reason;
    }
}
