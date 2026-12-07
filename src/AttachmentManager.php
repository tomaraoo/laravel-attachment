<?php

namespace Rft\LaravelAttachment;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Rft\LaravelAttachment\Models\FileAttachment;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AttachmentManager
{
    /**
     * Get the configured filesystem disk name (defaults to 'private' -> storage/app/private).
     */
    public function diskName(): string
    {
        return config('laravel-attachment.disk', 'private');
    }

    /**
     * Generate a unique hashed file_url token.
     */
    public function generateHashedUrl(string $originalName, string $modelClass): string
    {
        do {
            $hash = hash('sha256', Str::uuid()->toString() . '|' . $modelClass . '|' . $originalName . '|' . microtime(true) . '|' . random_bytes(16));
        } while (FileAttachment::query()->where('file_url', $hash)->exists());

        return $hash;
    }

    /**
     * Generate a unique 64-character SHA-256 hash token for public view/update/delete/download access.
     */
    public function generateFileHash(string $originalName, string $modelClass): string
    {
        return FileAttachment::generateUniqueFileHash($originalName, $modelClass);
    }

    /**
     * Store a single UploadedFile transactionally into storage/app/private and insert into file-attachment.
     */
    public function store(
        UploadedFile $file,
        Model|string $model,
        int|string|null $modelId = null,
        ?int $userId = null
    ): FileAttachment {
        [$modelClass, $resolvedModelId] = $this->resolveModelAndId($model, $modelId);
        $resolvedUserId = $userId ?? (Auth::id() ? (int) Auth::id() : null);
        $originalName = $file->getClientOriginalName();
        $hashedUrl = $this->generateHashedUrl($originalName, $modelClass);
        $fileHash = $this->generateFileHash($originalName, $modelClass);
        $disk = $this->diskName();

        return DB::transaction(function () use ($file, $modelClass, $resolvedModelId, $resolvedUserId, $originalName, $hashedUrl, $fileHash, $disk) {
            $storedPath = Storage::disk($disk)->putFileAs('', $file, $hashedUrl);

            if (! $storedPath) {
                throw new RuntimeException("Failed to store attachment file [{$originalName}] in private storage.");
            }

            try {
                return FileAttachment::create([
                    'model' => $modelClass,
                    'model_id' => $resolvedModelId,
                    'file_name' => $originalName,
                    'file_url' => $hashedUrl,
                    'file_hash' => $fileHash,
                    'user_id' => $resolvedUserId,
                    'created_at' => now(),
                ]);
            } catch (Throwable $e) {
                Storage::disk($disk)->delete($hashedUrl);
                throw $e;
            }
        });
    }

    /**
     * Store multiple UploadedFile instances transactionally.
     *
     * @param  iterable<UploadedFile>  $files
     * @return Collection<int, FileAttachment>
     */
    public function storeMany(
        iterable $files,
        Model|string $model,
        int|string|null $modelId = null,
        ?int $userId = null
    ): Collection {
        $storedPaths = [];
        $disk = $this->diskName();

        try {
            return DB::transaction(function () use ($files, $model, $modelId, $userId, &$storedPaths) {
                $attachments = collect();

                foreach ($files as $file) {
                    if ($file instanceof UploadedFile && $file->isValid()) {
                        $attachment = $this->store($file, $model, $modelId, $userId);
                        $storedPaths[] = $attachment->file_url;
                        $attachments->push($attachment);
                    }
                }

                return $attachments;
            });
        } catch (Throwable $e) {
            foreach ($storedPaths as $path) {
                Storage::disk($disk)->delete($path);
            }
            throw $e;
        }
    }

    /**
     * Store uploaded files directly from an HTTP Request for a given model.
     *
     * @return Collection<int, FileAttachment>
     */
    public function storeFromRequest(
        Request $request,
        Model|string $model,
        int|string|null $modelId = null,
        string $inputName = 'attachments',
        ?int $userId = null
    ): Collection {
        if (! $request->hasFile($inputName)) {
            return collect();
        }

        $files = $request->file($inputName);
        if (! is_array($files)) {
            $files = [$files];
        }

        return $this->storeMany($files, $model, $modelId, $userId);
    }

    /**
     * Find an attachment by its SHA-256 file_hash.
     */
    public function findByHash(string $fileHash): ?FileAttachment
    {
        return FileAttachment::query()->where('file_hash', $fileHash)->first();
    }

    /**
     * Find an attachment by its SHA-256 file_hash or fail with 404.
     */
    public function findByHashOrFail(string $fileHash): FileAttachment
    {
        return FileAttachment::query()->where('file_hash', $fileHash)->firstOrFail();
    }

    /**
     * Find an attachment by its file_hash or legacy file_url.
     */
    public function findByUrl(string $fileUrl): ?FileAttachment
    {
        return FileAttachment::findByHashOrUrl($fileUrl);
    }

    /**
     * Find an attachment by its file_hash or legacy file_url, or fail with 404.
     */
    public function findByUrlOrFail(string $fileUrl): FileAttachment
    {
        return FileAttachment::findByHashOrUrlOrFail($fileUrl);
    }

    /**
     * Find an attachment scoped to a specific model class (and optional model ID) by file_hash or file_url.
     */
    public function findForModel(Model|string $model, int|string|null $modelId, string $fileHashOrUrl): ?FileAttachment
    {
        [$modelClass, $resolvedModelId] = $this->resolveModelAndId($model, $modelId);

        $query = FileAttachment::query()
            ->where('model', $modelClass)
            ->where(function ($q) use ($fileHashOrUrl) {
                $q->where('file_hash', $fileHashOrUrl)
                    ->orWhere('file_url', $fileHashOrUrl);
            });

        if ($resolvedModelId !== null) {
            $query->where('model_id', $resolvedModelId);
        }

        return $query->first();
    }

    /**
     * Find an attachment scoped to a specific model class (and optional model ID) by file_hash or file_url, or fail with 404.
     */
    public function findForModelOrFail(Model|string $model, int|string|null $modelId, string $fileHashOrUrl): FileAttachment
    {
        [$modelClass, $resolvedModelId] = $this->resolveModelAndId($model, $modelId);

        $query = FileAttachment::query()
            ->where('model', $modelClass)
            ->where(function ($q) use ($fileHashOrUrl) {
                $q->where('file_hash', $fileHashOrUrl)
                    ->orWhere('file_url', $fileHashOrUrl);
            });

        if ($resolvedModelId !== null) {
            $query->where('model_id', $resolvedModelId);
        }

        return $query->firstOrFail();
    }

    /**
     * Retrieve all attachments for a given model class (and optional model ID).
     *
     * @return Collection<int, FileAttachment>
     */
    public function forModel(Model|string $model, int|string|null $modelId = null): Collection
    {
        [$modelClass, $resolvedModelId] = $this->resolveModelAndId($model, $modelId);

        $query = FileAttachment::query()
            ->where('model', $modelClass)
            ->orderByDesc('id');

        if ($resolvedModelId !== null) {
            $query->where('model_id', $resolvedModelId);
        }

        return $query->get();
    }

    /**
     * Stream (view inline) or download an attachment via a FileAttachment instance, its file_hash, or legacy file_url.
     */
    public function response(FileAttachment|string $attachment, bool $download = false): StreamedResponse
    {
        $record = $attachment instanceof FileAttachment
            ? $attachment
            : $this->findByUrlOrFail($attachment);

        $diskName = $this->diskName();
        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk($diskName);
        $storagePath = $record->getStoragePath();

        abort_unless(
            $disk->exists($storagePath),
            404,
            'Attachment file not found in private storage.'
        );

        $mimeType = $disk->mimeType($storagePath) ?: 'application/octet-stream';
        $headers = [
            'Content-Type' => $mimeType,
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($download) {
            return $disk->download($storagePath, $record->file_name, $headers);
        }

        return $disk->response($storagePath, $record->file_name, $headers);
    }

    /**
     * Stream (view inline) an attachment via a FileAttachment instance, file_hash, or file_url.
     */
    public function stream(FileAttachment|string $attachment): StreamedResponse
    {
        return $this->response($attachment, false);
    }

    /**
     * Download an attachment via a FileAttachment instance, file_hash, or file_url.
     */
    public function download(FileAttachment|string $attachment): StreamedResponse
    {
        return $this->response($attachment, true);
    }

    /**
     * Replace (update) an existing attachment transactionally by its file_hash (or legacy file_url).
     * Because FileAttachment records are immutable, this creates a new attachment bound to the same
     * model/model_id and deletes the old attachment and physical file atomically.
     */
    public function replaceByHash(string $fileHashOrUrl, UploadedFile $newFile, ?int $userId = null): FileAttachment
    {
        $existing = $this->findByUrlOrFail($fileHashOrUrl);

        return DB::transaction(function () use ($existing, $newFile, $userId): FileAttachment {
            $replacement = $this->store(
                $newFile,
                (string) $existing->model,
                $existing->model_id,
                $userId ?? $existing->user_id
            );

            $existing->delete();

            return $replacement;
        });
    }

    /**
     * Delete an attachment transactionally by its file_hash (or legacy file_url).
     */
    public function deleteByHash(string $fileHashOrUrl): bool
    {
        $attachment = $this->findByUrlOrFail($fileHashOrUrl);

        return DB::transaction(function () use ($attachment) {
            return (bool) $attachment->delete();
        });
    }

    /**
     * Delete an attachment transactionally by its hashed file_url (or file_hash).
     */
    public function deleteByUrl(string $fileUrl): bool
    {
        return $this->deleteByHash($fileUrl);
    }

    /**
     * Delete a specific attachment belonging to a model record transactionally by file_hash or file_url.
     */
    public function deleteForModelByUrl(Model|string $model, int|string|null $modelId, string $fileUrl): bool
    {
        $attachment = $this->findForModelOrFail($model, $modelId, $fileUrl);

        return DB::transaction(function () use ($attachment) {
            return (bool) $attachment->delete();
        });
    }

    /**
     * Delete all attachments belonging to a specific model record transactionally.
     */
    public function deleteForModel(Model|string $model, int|string|null $modelId = null): int
    {
        $attachments = $this->forModel($model, $modelId);

        return DB::transaction(function () use ($attachments) {
            $deletedCount = 0;

            foreach ($attachments as $attachment) {
                if ($attachment->delete()) {
                    $deletedCount++;
                }
            }

            return $deletedCount;
        });
    }

    /**
     * Resolve model class name and primary key ID from a Model instance or class string.
     *
     * @return array{0: string, 1: int|string|null}
     */
    public function resolveModelAndId(Model|string $model, int|string|null $modelId = null): array
    {
        if ($model instanceof Model) {
            return [get_class($model), $this->normalizeModelId($modelId ?? $model->getKey())];
        }

        return [ltrim($model, '\\'), $this->normalizeModelId($modelId)];
    }

    /**
     * Normalize a model ID to a clean integer when numeric (prevents formatted/stringified numbers).
     */
    protected function normalizeModelId(int|string|null $modelId): int|string|null
    {
        if ($modelId === null || is_int($modelId)) {
            return $modelId;
        }

        $trimmed = trim($modelId);

        if ($trimmed === '') {
            return null;
        }

        if (ctype_digit($trimmed)) {
            return (int) $trimmed;
        }

        return $trimmed;
    }
}
