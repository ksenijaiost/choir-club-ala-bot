<?php

declare(strict_types=1);

namespace App\Domain;

final class MemberEventAction
{
    public const EXCLUDE = 'exclude';

    public const RESTORE = 'restore';

    public const DELETE_FULL = 'delete_full';
}