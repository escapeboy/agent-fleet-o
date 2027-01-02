<?php

namespace App\Domain\Integration\Enums;

enum ConnectionHealthState: string
{
    case Ok = 'ok';
    case ExpiringSoon = 'expiring_soon';
    case ReconnectRequired = 'reconnect_required';
    case MissingPermissions = 'missing_permissions';

    public function label(): string
    {
        return match ($this) {
            self::Ok => 'Healthy',
            self::ExpiringSoon => 'Expiring soon',
            self::ReconnectRequired => 'Reconnect required',
            self::MissingPermissions => 'Missing permissions',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Ok => 'bg-green-100 text-green-800',
            self::ExpiringSoon => 'bg-yellow-100 text-yellow-800',
            self::ReconnectRequired => 'bg-orange-100 text-orange-800',
            self::MissingPermissions => 'bg-amber-100 text-amber-800',
        };
    }
}
