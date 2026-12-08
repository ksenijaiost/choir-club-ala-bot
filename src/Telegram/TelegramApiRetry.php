<?php

declare(strict_types=1);

namespace App\Telegram;

use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;

final class TelegramApiRetry
{
    private const MAX_RETRY_AFTER = 20;

    private const NETWORK_RETRIES = 1;

    /**
     * @template T
     *
     * @param callable(): T $action
     * @return T
     */
    public static function run(callable $action): mixed
    {
        $networkAttempts = 0;

        while (true) {
            try {
                return $action();
            } catch (TelegramException $e) {
                if (self::isRateLimited($e)) {
                    $wait = self::retryAfterSeconds($e);
                    if ($wait <= self::MAX_RETRY_AFTER) {
                        if ($wait > 0) {
                            sleep($wait);
                        }

                        continue;
                    }
                }

                throw $e;
            } catch (\Throwable $e) {
                if ($networkAttempts < self::NETWORK_RETRIES && self::isTransientNetwork($e)) {
                    $networkAttempts++;
                    usleep(500_000);

                    continue;
                }

                throw $e;
            }
        }
    }

    public static function isRateLimited(TelegramException $e): bool
    {
        if ($e->getCode() === 429) {
            return true;
        }

        return str_contains($e->getMessage(), 'Too Many Requests');
    }

    public static function retryAfterSeconds(TelegramException $e): int
    {
        if ($e->hasParameter('retry_after')) {
            return max(0, (int) $e->getParameter('retry_after'));
        }

        if (preg_match('/retry after (\d+)/i', $e->getMessage(), $m) === 1) {
            return max(0, (int) $m[1]);
        }

        return 0;
    }

    private static function isTransientNetwork(\Throwable $e): bool
    {
        $lower = mb_strtolower($e->getMessage());

        return str_contains($lower, 'timed out')
            || str_contains($lower, 'timeout')
            || str_contains($lower, 'curl error')
            || str_contains($lower, 'connection refused')
            || str_contains($lower, 'could not resolve host')
            || str_contains($lower, 'failed to connect');
    }
}