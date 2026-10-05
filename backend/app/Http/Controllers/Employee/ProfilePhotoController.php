<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfilePhotoController extends Controller
{
    public function __invoke(Request $request): StreamedResponse
    {
        $path = $request->user()->employee?->profile_photo_path;
        $disk = Storage::disk('local');
        abort_unless(is_string($path) && str_starts_with($path, 'employee-photos/') && ! str_contains($path, '..')
            && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp'], true) && $disk->exists($path), 404);
        $image = @getimagesize($disk->path($path));
        abort_unless(is_array($image) && in_array($image['mime'] ?? null, ['image/jpeg', 'image/png', 'image/webp'], true), 404);

        return $disk->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
