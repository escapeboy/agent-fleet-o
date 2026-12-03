<?php

namespace App\Http\Resources\Api\V1;

use App\Domain\Audit\Models\AuditEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AuditEntryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var AuditEntry $entry */
        $entry = $this->resource;

        return [
            'id' => $this->id,
            'event' => $this->event,
            'user_id' => $this->user_id,
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            'properties' => $this->properties,
            'ip_address' => $this->ip_address,
            'created_at' => $this->created_at?->toISOString(),
            'entry_hash' => $entry->entry_hash,
            'prev_hash' => $entry->prev_hash,
        ];
    }
}
