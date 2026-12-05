<?php

namespace App\Http\Resources;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Generation */
class GenerationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $imageExpired = $this->image_url_expires_at?->isPast() ?? false;

        return [
            'id' => $this->id,
            'prompt' => $this->prompt,
            'size' => $this->size,
            'quality' => $this->quality,
            'reference_images' => $this->reference_images,
            'status' => $this->status,
            // Money goes to the browser as exact strings; JavaScript never does arithmetic on it.
            'estimated_cost' => Money::format($this->estimated_cost),
            'max_cost' => Money::format($this->max_cost),
            'charged' => $this->charged === null ? null : Money::format($this->charged),
            'image_url' => $imageExpired ? null : $this->image_url,
            'image_expired' => $imageExpired,
            'error_code' => $this->error_code,
            'error_message' => $this->error_message,
            // Pending with a reason means we are waiting out a rate limit or overload, not stuck.
            'retrying' => $this->status === GenerationStatus::Pending && $this->error_code !== null,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
