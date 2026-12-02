<?php

namespace Rft\LaravelAttachment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Rft\LaravelAttachment\Facades\Attachment;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FileAttachment extends Model
{
    /**
     * Disable updated_at timestamp since records are immutable (insert and delete only).
     */
    public const CREATED_AT = 'created_at';
    public const UPDATED_AT = null;

    public $timestamps = false;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'model',
        'model_id',
        'file_name',
        'file_url',
        'file_hash',
        'user_id',
        'created_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'model_id' => 'integer',
        'user_id' => 'integer',
        'created_at' => 'datetime',
    ];

    /**
     * The accessors to append to the model's array/JSON form.
     *
     * @var array<int, string>
     */
    protected $appends = [
        'view_url',
        'download_url',
        'is_image',
        'is_viewable',
        'extension',
    ];

    /**
     * Get the table associated with the model.
     */
    public function getTable(): string
    {
        return config('laravel-attachment.table', 'file-attachement');
    }

    /**
     * Get the route key for the model (always use hashed file_hash).
     */
    public function getRouteKeyName(): string
    {
        return 'file_hash';
    }

    /**
     * Boot the model and enforce transactional immutability (insert & delete only).
     */
    protected static function booted(): void
    {
        static::creating(function (self $attachment) {
            if (empty($attachment->file_hash)) {
                $attachment->file_hash = self::generateUniqueFileHash(
                    (string) ($attachment->file_name ?? ''),
                    (string) ($attachment->model ?? '')
                );
            }

            if (empty($attachment->created_at)) {
                $attachment->created_at = now();
            }
        });

        static::updating(function () {
            throw new LogicException(
                'FileAttachment is transactional and immutable. Updating existing attachment records is not allowed; only insert and delete operations are permitted.'
            );
        });

        static::deleted(function (self $attachment) {
            $disk = config('laravel-attachment.disk', 'private');
            $storagePath = $attachment->getStoragePath();

            if (Storage::disk($disk)->exists($storagePath)) {
                Storage::disk($disk)->delete($storagePath);
            }
        });
    }

    /**
     * Generate a unique 64-character SHA-256 hash token for public view/update/delete/download access.
     */
    public static function generateUniqueFileHash(string $originalName = '', string $modelClass = ''): string
    {
        do {
            $hash = hash('sha256', Str::uuid()->toString() . '|' . $modelClass . '|' . $originalName . '|' . microtime(true) . '|' . random_bytes(16));
        } while (self::query()->where('file_hash', $hash)->exists());

        return $hash;
    }

    /**
     * Find an attachment by its SHA-256 file_hash or fallback file_url.
     */
    public static function findByHashOrUrl(string $token): ?self
    {
        return self::query()
            ->where('file_hash', $token)
            ->orWhere('file_url', $token)
            ->first();
    }

    /**
     * Find an attachment by its SHA-256 file_hash or fallback file_url, or fail with 404.
     */
    public static function findByHashOrUrlOrFail(string $token): self
    {
        return self::query()
            ->where('file_hash', $token)
            ->orWhere('file_url', $token)
            ->firstOrFail();
    }

    /**
     * Prevent direct update calls on the query builder from model instance.
     */
    public function update(array $attributes = [], array $options = []): bool
    {
        throw new LogicException(
            'FileAttachment is transactional and immutable. Updating existing attachment records is not allowed; only insert and delete operations are permitted.'
        );
    }

    /**
     * Polymorphic relation to the parent model (e.g., App\Models\Senior).
     */
    public function attachable(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'model', 'model_id');
    }

    /**
     * User who uploaded the attachment.
     */
    public function user(): BelongsTo
    {
        $userModel = config('auth.providers.users.model', \App\Models\User::class);

        return $this->belongsTo($userModel, 'user_id');
    }

    /**
     * Relative path inside storage/app/private where the physical file is stored.
     */
    public function getStoragePath(): string
    {
        return $this->file_url;
    }

    /**
     * Full filesystem path to the stored file in storage/app/private.
     */
    public function getFullPath(): string
    {
        $disk = config('laravel-attachment.disk', 'private');

        return Storage::disk($disk)->path($this->getStoragePath());
    }

    /**
     * Check whether the underlying file exists in storage/app/private.
     */
    public function fileExists(): bool
    {
        $disk = config('laravel-attachment.disk', 'private');

        return Storage::disk($disk)->exists($this->getStoragePath());
    }

    /**
     * Stream (view inline) this attachment directly from a controller.
     */
    public function stream(): StreamedResponse
    {
        return Attachment::stream($this);
    }

    /**
     * Download this attachment directly from a controller.
     */
    public function download(): StreamedResponse
    {
        return Attachment::download($this);
    }

    /**
     * URL access point for viewing/streaming the attachment inline using its file_hash.
     */
    public function getViewUrlAttribute(): ?string
    {
        if (! Route::has('rft.attachments.show')) {
            return null;
        }

        return route('rft.attachments.show', ['file_url' => $this->file_hash ?: $this->file_url]);
    }

    /**
     * URL access point for downloading the attachment using its file_hash.
     */
    public function getDownloadUrlAttribute(): ?string
    {
        if (Route::has('rft.attachments.download')) {
            return route('rft.attachments.download', ['file_url' => $this->file_hash ?: $this->file_url]);
        }

        if (! Route::has('rft.attachments.show')) {
            return null;
        }

        return route('rft.attachments.show', ['file_url' => $this->file_hash ?: $this->file_url, 'download' => 1]);
    }

    /**
     * File extension derived from original file_name.
     */
    public function getExtensionAttribute(): string
    {
        return strtolower(pathinfo($this->file_name, PATHINFO_EXTENSION));
    }

    /**
     * Determine whether the file is an image for preview purposes.
     */
    public function getIsImageAttribute(): bool
    {
        return in_array($this->extension, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg'], true);
    }

    /**
     * Determine whether the file can be previewed inline in the browser.
     */
    public function getIsViewableAttribute(): bool
    {
        $nonViewable = array_map(
            'strtolower',
            (array) config('laravel-attachment.non_viewable_extensions', ['xls', 'xlsx', 'xlsm', 'xlsb'])
        );

        return ! in_array($this->extension, $nonViewable, true);
    }
}
