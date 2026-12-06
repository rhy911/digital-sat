<?php

namespace App\Http\Controllers;

use App\Models\BlogMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BlogMediaController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'image' => ['required', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp'],
            'upload_token' => ['required', 'string'],
        ]);
        $context = BlogMedia::tokenContext($request->string('upload_token')->toString(), $request->user(), matchPost: false);
        $file = $request->file('image');
        $size = getimagesize($file->getPathname());
        $extension = match ($file->getMimeType()) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', default => null,
        };
        if (! $extension || ! $size || $size['mime'] !== $file->getMimeType()) {
            throw ValidationException::withMessages(['image' => 'Choose a valid JPEG, PNG, or WebP image up to 5 MB.']);
        }
        $ulid = (string) Str::ulid();
        $path = 'blog-media/'.$ulid.'.'.$extension;
        $disk = Storage::disk('local');
        $media = null;
        try {
            $media = BlogMedia::create([
                'ulid' => $ulid, 'user_id' => $request->user()->id, 'upload_batch' => $context['batch'],
                'path' => $path, 'mime_type' => $file->getMimeType(), 'size' => $file->getSize(),
                'width' => $size[0], 'height' => $size[1], 'expires_at' => now()->addDay(),
            ]);
            if (! $disk->putFileAs('blog-media', $file, $ulid.'.'.$extension)) {
                throw new \RuntimeException('The image could not be stored. Please retry.');
            }
        } catch (\Throwable $error) {
            report($error);
            // Keep a reclaimable row if deleting a partially written file fails.
            if ($media) {
                try {
                    $media->update(['expires_at' => now()]);
                    if ($disk->delete($path)) {
                        $media->delete();
                    }
                } catch (\Throwable $cleanupError) {
                    report($cleanupError);
                }
            }

            return response()->json(['message' => 'The image could not be stored. Please retry.'], 503);
        }

        return response()->json(['id' => $media->ulid, 'url' => $media->url(), 'width' => $media->width, 'height' => $media->height], 201);
    }

    public function show(Request $request, BlogMedia $media): BinaryFileResponse
    {
        if ($media->blog_post_id !== null) {
            $post = $media->post;
            abort_unless($post !== null, 404);
            $this->authorize('view', $post);
        } else {
            abort_unless($media->expires_at?->isFuture(), 404);
            abort_unless($request->user()->role === 'admin' || (int) $media->user_id === (int) $request->user()->id, 403);
        }
        $disk = Storage::disk('local');
        abort_unless($disk->exists($media->path), 404);

        return response()->file($disk->path($media->path), [
            'Content-Type' => $media->mime_type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
