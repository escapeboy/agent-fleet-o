<?php

namespace App\Domain\Project\Enums;

enum ProjectRunDeliveryStatus: string
{
    case Delivered = 'delivered';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Delivered => 'Delivered',
            self::Failed => 'Not delivered',
        };
    }
}
