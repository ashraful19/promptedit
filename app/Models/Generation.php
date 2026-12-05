<?php

namespace App\Models;

use App\Enums\GenerationStatus;
use Database\Factories\GenerationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id', 'idempotency_key', 'pixelforge_id', 'status', 'prompt', 'size', 'quality', 'reference_images',
    'estimated_cost', 'max_cost', 'held', 'provider_cost', 'charged', 'usage', 'rates',
    'image_url', 'image_url_expires_at', 'error_code', 'error_message', 'completed_at',
])]
class Generation extends Model
{
    /** @use HasFactory<GenerationFactory> */
    use HasFactory;

    public const SIZES = ['1024x1024', '1536x1024', '1024x1536'];

    public const QUALITIES = ['low', 'medium', 'high'];

    /** Pixelforge's limits, mirrored so users see problems before we spend an API call. */
    public const MAX_PROMPT_LENGTH = 4000;

    public const MAX_REFERENCE_IMAGES = 4;

    protected $attributes = [
        'status' => 'pending',
        'held' => 0,
    ];

    protected function casts(): array
    {
        return [
            'status' => GenerationStatus::class,
            'reference_images' => 'array',
            'usage' => 'array',
            'rates' => 'array',
            'estimated_cost' => 'integer',
            'max_cost' => 'integer',
            'held' => 'integer',
            'provider_cost' => 'integer',
            'charged' => 'integer',
            'image_url_expires_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Whether a status reported by Pixelforge moves this generation forward.
     *
     * Final states never change, with one exception: a local failure recorded before
     * Pixelforge confirmed the generation (we gave up retrying, but it was created after all).
     */
    public function canAdvanceTo(GenerationStatus $status): bool
    {
        if ($this->status->isFinal()) {
            return $this->pixelforge_id === null;
        }

        return $status->rank() > $this->status->rank();
    }

    /** The POST /v1/generations body. Unknown fields are rejected by Pixelforge, so send exactly these. */
    public function toPixelforgeRequest(): array
    {
        return array_filter([
            'prompt' => $this->prompt,
            'size' => $this->size,
            'quality' => $this->quality,
            'reference_images' => $this->reference_images ?: null,
            // Lets results find this generation before the create call returns. A UUID, unlike our
            // auto-increment id, is never reused (e.g. after a database reset with the same API key).
            'metadata' => ['generation_key' => $this->idempotency_key],
        ], fn ($value) => $value !== null);
    }
}
