<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\UserProfilePhotoRepository;
use App\Repositories\UserRepository;
use App\Telegram\TelegramHtml;
use App\Text\TextRepository;

final class ProfileSummaryPresenter
{
    private const ABOUT_PREVIEW_LEN = 100;

    public function __construct(
        private readonly TextRepository $texts,
        private readonly UserRepository $users,
        private readonly ProfileBirthdayFormatter $birthdays,
        private readonly UserProfilePhotoRepository $photos,
    ) {
    }

    /**
     * @param array<string, mixed> $user
     * @return array{real_name: string, birthday: string, photos: string, about: string}
     */
    public function myProfileFieldLines(array $user, bool $includeBirthYear): array
    {
        $notSpecified = $this->texts->get('profile.field_not_specified');

        $first = trim((string) ($user['real_first_name'] ?? ''));
        $last = trim((string) ($user['real_last_name'] ?? ''));
        $realName = trim($first . ' ' . $last);
        if ($realName === '') {
            $realName = $notSpecified;
        }

        $birthday = $this->birthdays->formatForUser($user, $includeBirthYear);
        if ($birthday === '') {
            $birthday = $notSpecified;
        }

        $photoCount = $this->photos->countForUser((int) ($user['id'] ?? 0));
        $photos = $this->texts->get('profile.card_photos_count', [
            'count' => (string) $photoCount,
            'max' => (string) UserProfilePhotoRepository::MAX_PHOTOS,
        ]);

        $aboutRaw = trim((string) ($user['about_text'] ?? ''));
        $about = $aboutRaw === ''
            ? $notSpecified
            : $this->aboutPreviewPlain($aboutRaw);

        return [
            'real_name' => $realName,
            'birthday' => $birthday,
            'photos' => $photos,
            'about' => $about,
        ];
    }

    public function aboutPreviewPlain(string $storedHtmlOrText): string
    {
        $plain = TelegramHtml::plainText($storedHtmlOrText);
        if ($plain === '') {
            return '';
        }

        if (mb_strlen($plain) <= self::ABOUT_PREVIEW_LEN) {
            return $plain;
        }

        $slice = mb_substr($plain, 0, self::ABOUT_PREVIEW_LEN);
        $lastSpace = mb_strrpos($slice, ' ');
        if ($lastSpace !== false && $lastSpace > 20) {
            $slice = mb_substr($slice, 0, $lastSpace);
        }

        return rtrim($slice) . '…';
    }
}