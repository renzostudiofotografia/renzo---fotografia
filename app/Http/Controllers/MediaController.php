<?php

namespace App\Http\Controllers;

use App\CloudflareR2;
use App\Models\MediaAsset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MediaController extends Controller
{
    public function __construct(public CloudflareR2 $r2) {}

    public function show(MediaAsset $asset): BinaryFileResponse|RedirectResponse|StreamedResponse
    {
        $disk = Storage::disk('local');
        if ($this->r2->isR2Image($asset)) {
            $availableUrl = $this->r2->availableImageUrl($asset);
            if ($availableUrl !== null) {
                return redirect()->away($availableUrl, 302, ['Cache-Control' => 'private, max-age=60']);
            }

            if ($disk->exists($asset->path)) {
                return $this->localFile($asset, 60);
            }

            $image = $this->r2->readImage($asset);
            if ($image !== null) {
                return response()->stream(function () use ($image): void {
                    $stream = $image->resource();
                    try {
                        fpassthru($stream);
                    } finally {
                        fclose($stream);
                    }
                }, 200, [
                    'Content-Type' => $asset->mime_type,
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'public, max-age=300',
                ]);
            }
        }

        $r2Url = $this->r2->deliveryUrl($asset);
        if ($r2Url !== null) {
            return redirect()->away($r2Url, 302, ['Cache-Control' => 'private, max-age=300']);
        }

        if ($asset->provider === 'cloudflare' && str_starts_with($asset->cloudflare_url ?? '', 'https://imagedelivery.net/')) {
            return redirect()->away($asset->cloudflare_url);
        }
        abort_unless($disk->exists($asset->path), 404);

        return $this->localFile($asset, 86400);
    }

    private function localFile(MediaAsset $asset, int $cacheSeconds): BinaryFileResponse
    {
        return response()->file(Storage::disk('local')->path($asset->path), [
            'Content-Type' => $asset->mime_type, 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age='.$cacheSeconds,
        ]);
    }
}
