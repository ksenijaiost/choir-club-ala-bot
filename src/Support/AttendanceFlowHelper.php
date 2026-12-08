<?php

declare(strict_types=1);

namespace App\Support;

use App\Repositories\UserFlowRepository;

final class AttendanceFlowHelper
{
    private const ATTENDANCE_FLOWS = [
        'absence_reason',
        'checkin_edit',
    ];

    public static function clearIfAttendance(UserFlowRepository $flows, int $telegramId): void
    {
        $state = $flows->get($telegramId);
        if ($state === null) {
            return;
        }

        $flow = (string) ($state['flow'] ?? '');
        if (in_array($flow, self::ATTENDANCE_FLOWS, true)) {
            $flows->clear($telegramId);
        }
    }
}