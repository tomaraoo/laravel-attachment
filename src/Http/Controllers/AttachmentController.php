<?php

namespace Rft\LaravelAttachment\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Rft\LaravelAttachment\Facades\Attachment;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttachmentController extends Controller
{
    /**
     * View (stream inline) or download (?download=1) an attachment by its file_hash (or legacy file_url).
     */
    public function show(Request $request, string $file_url): StreamedResponse
    {
        $download = $request->boolean('download', false);

        return Attachment::response($file_url, $download);
    }

    /**
     * Force-download an attachment by its file_hash (or legacy file_url).
     */
    public function download(string $file_url): StreamedResponse
    {
        return Attachment::download($file_url);
    }

    /**
     * Replace (update) an attachment by its file_hash (or legacy file_url).
     */
    public function update(Request $request, string $file_url): JsonResponse
    {
        $maxSize = (int) config('laravel-attachment.max_file_size', 10240);
        $allowedMimes = (array) config('laravel-attachment.allowed_mimes', []);
        $rules = ['required', 'file', 'max:' . $maxSize];
        if (! empty($allowedMimes)) {
            $rules[] = 'mimes:' . implode(',', $allowedMimes);
        }

        $request->validate(['file' => $rules]);

        /** @var UploadedFile $file */
        $file = $request->file('file');
        $replacement = Attachment::replaceByHash($file_url, $file, Auth::id() ? (int) Auth::id() : null);

        return response()->json([
            'ok' => true,
            'attachment' => $replacement,
        ]);
    }

    /**
     * Delete an attachment by its file_hash (or legacy file_url).
     */
    public function destroy(string $file_url): JsonResponse
    {
        Attachment::deleteByHash($file_url);

        return response()->json([
            'ok' => true,
        ]);
    }
}
