<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\BroadcastRepository;
use App\Telegram\TelegramHtml;
use App\Text\TextRepository;

final class BroadcastMessageComposer
{
    public function __construct(
        private readonly TextRepository $texts,
        private readonly UserRolePresenter $roles,
    ) {
    }

    /**
     * @param array<string, mixed> $broadcast
     * @param array<string, mixed>|null $author
     */
    public function recipientHtml(array $broadcast, ?array $author, bool $appendReadMarked = false): string
    {
        $body = (string) ($broadcast['text'] ?? '');
        $header = TelegramHtml::escape($this->texts->get('broadcast.message_header', [
            'author' => $author !== null
                ? $this->roles->displayNameWithBadge($author)
                : '—',
        ]));
        $text = $header . "\n\n" . $body;
        if ($appendReadMarked) {
            $text .= "\n\n" . TelegramHtml::escape($this->texts->get('broadcast.read_marked'));
        }

        return $text;
    }

    /**
     * @param array<string, mixed> $broadcast
     * @param array<string, mixed>|null $author
     */
    public function recipientHtmlWithReadState(
        array $broadcast,
        ?array $author,
        int $userId,
        BroadcastRepository $broadcasts,
    ): string {
        $broadcastId = (int) ($broadcast['id'] ?? 0);
        $read = false;
        if ((string) ($broadcast['kind'] ?? '') === BroadcastRepository::KIND_TEXT) {
            foreach ($broadcasts->listRecipients($broadcastId) as $row) {
                if ((int) ($row['user_id'] ?? 0) === $userId && ($row['read_at'] ?? null) !== null) {
                    $read = true;
                    break;
                }
            }
        }

        return $this->recipientHtml($broadcast, $author, $read);
    }
}