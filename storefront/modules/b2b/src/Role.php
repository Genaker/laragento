<?php

namespace Laragento\B2B;

/** What a customer may do in the own company */
enum Role: string
{
    case Supervisor = 'supervisor';
    case Approver = 'approver';
    case Buyer = 'buyer';
    case Viewer = 'viewer';

    /** Adds and removes customers, chooses their roles, changes the addresses */
    public function canManage(): bool
    {
        return $this === self::Supervisor;
    }

    /** Orders of the others, when they have to be approved. The own ones do not wait */
    public function canApprove(): bool
    {
        return $this === self::Supervisor || $this === self::Approver;
    }

    /** The orders of the whole company */
    public function canSee(): bool
    {
        return $this !== self::Buyer;
    }

    public function canOrder(): bool
    {
        return $this !== self::Viewer;
    }

    public function label(): string
    {
        return match ($this) {
            self::Supervisor => __('Supervisor'),
            self::Approver => __('Approves orders'),
            self::Buyer => __('Buyer'),
            self::Viewer => __('Only looks'),
        };
    }
}
