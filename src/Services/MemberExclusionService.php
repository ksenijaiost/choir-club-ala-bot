<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\MemberEventAction;
use App\Domain\UserRole;
use App\Domain\UserStatus;
use App\Repositories\BroadcastRepository;
use App\Repositories\MaterialRepository;
use App\Repositories\MemberEventRepository;
use App\Repositories\ProgramRepository;
use App\Repositories\UserProfilePhotoRepository;
use App\Repositories\UserRepository;

final class MemberExclusionService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly MemberEventRepository $memberEvents,
        private readonly BroadcastRepository $broadcasts,
        private readonly ProgramRepository $programs,
        private readonly MaterialRepository $materials,
        private readonly UserProfilePhotoRepository $profilePhotos,
    ) {
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $actor
     */
    public function canExclude(array $target, array $actor): bool
    {
        if ((int) ($target['id'] ?? 0) === (int) ($actor['id'] ?? 0)) {
            return false;
        }

        $role = (string) ($target['role'] ?? '');
        if (in_array($role, [UserRole::OWNER, UserRole::CONDUCTOR], true)) {
            return false;
        }

        return (string) ($target['status'] ?? '') === UserStatus::ACTIVE;
    }

    /**
     * @param array<string, mixed> $target
     */
    public function canRestore(array $target): bool
    {
        return (string) ($target['status'] ?? '') === UserStatus::EXCLUDED;
    }

    /**
     * @param array<string, mixed> $target
     * @param array<string, mixed> $actor
     */
    public function canPurge(array $target, array $actor): bool
    {
        if ((int) ($target['id'] ?? 0) === (int) ($actor['id'] ?? 0)) {
            return false;
        }

        $role = (string) ($target['role'] ?? '');
        if (in_array($role, [UserRole::CONDUCTOR, UserRole::ADMIN, UserRole::OWNER], true)) {
            return false;
        }

        return (string) ($target['status'] ?? '') === UserStatus::EXCLUDED;
    }

    public function exclude(int $actorUserId, int $targetUserId): void
    {
        $actor = $this->users->findById($actorUserId);
        $target = $this->users->findById($targetUserId);
        if ($actor === null || $target === null || !$this->canExclude($target, $actor)) {
            throw new \InvalidArgumentException('Cannot exclude user');
        }

        $this->users->markExcluded($targetUserId);
        $this->memberEvents->record(
            $targetUserId,
            $actorUserId,
            MemberEventAction::EXCLUDE,
            (int) ($target['telegram_id'] ?? 0),
            (string) ($target['display_name'] ?? ''),
        );
    }

    public function restore(int $actorUserId, int $targetUserId): void
    {
        $target = $this->users->findById($targetUserId);
        if ($target === null || !$this->canRestore($target)) {
            throw new \InvalidArgumentException('Cannot restore user');
        }

        $this->users->restoreFromExclusion($targetUserId);
        $this->memberEvents->record(
            $targetUserId,
            $actorUserId,
            MemberEventAction::RESTORE,
            (int) ($target['telegram_id'] ?? 0),
            (string) ($target['display_name'] ?? ''),
        );
    }

    /**
     * @return array{telegram_id: int, display_name: string}
     */
    public function purgeExcluded(int $actorUserId, int $targetUserId): array
    {
        $actor = $this->users->findById($actorUserId);
        $target = $this->users->findById($targetUserId);
        if ($actor === null || $target === null || !$this->canPurge($target, $actor)) {
            throw new \InvalidArgumentException('Cannot purge user');
        }

        $telegramId = (int) ($target['telegram_id'] ?? 0);
        $displayName = (string) ($target['display_name'] ?? '');

        $this->memberEvents->record(
            $targetUserId,
            $actorUserId,
            MemberEventAction::DELETE_FULL,
            $telegramId,
            $displayName,
        );

        $this->broadcasts->reassignAuthor($targetUserId, $actorUserId);
        $this->programs->reassignCreator($targetUserId, $actorUserId);
        $this->materials->reassignUploader($targetUserId, $actorUserId);
        $this->profilePhotos->deleteAllForUser($targetUserId);
        $this->users->deleteById($targetUserId);

        return ['telegram_id' => $telegramId, 'display_name' => $displayName];
    }
}