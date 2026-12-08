<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\UserRole;
use App\Domain\VoicePart;
use App\Repositories\UserRepository;
use App\Text\TextRepository;

final class ChoirMemberSearchService
{
    public const MAX_RESULTS = 20;

    public function __construct(
        private readonly UserRepository $users,
        private readonly TextRepository $texts,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listByVoicePart(string $voicePart): array
    {
        if (!VoicePart::isValid($voicePart)) {
            return [];
        }

        $rows = $this->users->listActiveDirectoryMembers();
        $filtered = [];
        foreach ($rows as $row) {
            if (VoicePartRules::isConductor($row)) {
                continue;
            }
            if ((string) ($row['voice_part'] ?? '') === $voicePart) {
                $filtered[] = $row;
            }
        }

        usort($filtered, fn (array $a, array $b): int => mb_strtolower((string) $a['display_name'])
            <=> mb_strtolower((string) $b['display_name']));

        return $filtered;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listConductors(): array
    {
        $out = [];
        foreach ($this->users->listActiveDirectoryMembers() as $row) {
            if ((string) ($row['role'] ?? '') === UserRole::CONDUCTOR) {
                $out[] = $row;
            }
        }

        usort($out, fn (array $a, array $b): int => mb_strtolower((string) $a['display_name'])
            <=> mb_strtolower((string) $b['display_name']));

        return $out;
    }

    /**
     * @return array{status: 'ok'|'none'|'too_many', users?: list<array<string, mixed>>}
     */
    public function searchByName(string $query): array
    {
        $needle = $this->normalize($query);
        if (mb_strlen($needle) < 2) {
            return ['status' => 'none'];
        }

        $matches = [];
        foreach ($this->users->listActiveDirectoryMembers() as $row) {
            if ($this->nameMatches($row, $needle)) {
                $matches[] = $row;
            }
        }

        if ($matches === []) {
            return ['status' => 'none'];
        }

        if (count($matches) > self::MAX_RESULTS) {
            return ['status' => 'too_many'];
        }

        usort($matches, fn (array $a, array $b): int => mb_strtolower((string) $a['display_name'])
            <=> mb_strtolower((string) $b['display_name']));

        return ['status' => 'ok', 'users' => $matches];
    }

    /**
     * @return array{status: 'ok'|'none'|'too_many', users?: list<array<string, mixed>>}
     */
    public function searchByUsername(string $raw): array
    {
        $needle = $this->normalizeUsername($raw);
        if ($needle === '') {
            return ['status' => 'none'];
        }

        $exact = [];
        $partial = [];
        foreach ($this->users->listActiveDirectoryMembers() as $row) {
            $username = $this->normalizeUsername((string) ($row['telegram_username'] ?? ''));
            if ($username === '') {
                continue;
            }
            if ($username === $needle) {
                $exact[] = $row;
            } elseif (str_contains($username, $needle)) {
                $partial[] = $row;
            }
        }

        $matches = $exact !== [] ? $exact : $partial;
        if ($matches === []) {
            return ['status' => 'none'];
        }
        if (count($matches) > self::MAX_RESULTS) {
            return ['status' => 'too_many'];
        }

        return ['status' => 'ok', 'users' => $matches];
    }

    /**
     * @param array<string, mixed> $user
     */
    public function resultButtonLabel(array $user): string
    {
        $name = (string) ($user['display_name'] ?? '');
        $first = trim((string) ($user['real_first_name'] ?? ''));
        $last = trim((string) ($user['real_last_name'] ?? ''));
        $fi = trim($first . ' ' . $last);
        $part = VoicePartRules::partLabelForDisplay($this->texts, $user);
        if (VoicePartRules::isConductor($user)) {
            $part = $this->texts->get('profile.card_conductor_line');
        }

        if ($fi !== '' && $fi !== $name) {
            return $name . ' · ' . $fi . ' · ' . $part;
        }

        return $name . ' · ' . $part;
    }

    /**
     * @param array<string, mixed> $user
     */
    private function nameMatches(array $user, string $needle): bool
    {
        $haystacks = [];
        $haystacks[] = $this->normalize((string) ($user['display_name'] ?? ''));
        $first = trim((string) ($user['real_first_name'] ?? ''));
        $last = trim((string) ($user['real_last_name'] ?? ''));
        if ($first !== '') {
            $haystacks[] = $this->normalize($first);
        }
        if ($last !== '') {
            $haystacks[] = $this->normalize($last);
        }
        if ($first !== '' && $last !== '') {
            $haystacks[] = $this->normalize($first . ' ' . $last);
            $haystacks[] = $this->normalize($last . ' ' . $first);
        }

        foreach ($haystacks as $hay) {
            if ($hay !== '' && str_contains($hay, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = str_replace('ё', 'е', $value);

        return $value;
    }

    private function normalizeUsername(string $value): string
    {
        $value = ltrim(trim($value), '@');

        return mb_strtolower($value);
    }
}