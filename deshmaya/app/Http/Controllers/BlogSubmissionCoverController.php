<?php

namespace App\Http\Controllers;

use App\Models\BlogSubmission;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BlogSubmissionCoverController extends Controller
{
    public function show(BlogSubmission $submission): BinaryFileResponse
    {
        abort_unless(auth()->user()?->is_admin && auth()->user()?->is_active !== false, 403);
        abort_if(blank($submission->cover_image_path), 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($submission->cover_image_path), 404);

        $mimeType = $disk->mimeType($submission->cover_image_path);
        abort_unless(in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp', 'image/avif'], true), 404);

        $response = response()->file($disk->path($submission->cover_image_path), [
            'Content-Type' => $mimeType,
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
