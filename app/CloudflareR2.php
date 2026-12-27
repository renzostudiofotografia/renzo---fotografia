<?php

namespace App;

use App\Models\MediaAsset;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class CloudflareR2
{
    public function configured(): bool
    {
        return $this->hasBucketCredentials() && $this->publicOrigin() !== null;
    }

    private function hasBucketCredentials(): bool
    {
        $accountId = config('services.cloudflare_r2.account_id');
        $bucket = config('services.cloudflare_r2.bucket');
        $accessKeyId = config('services.cloudflare_r2.access_key_id');
        $secretAccessKey = config('services.cloudflare_r2.secret_access_key');

        return is_string($accountId) && preg_match('/\A[a-f0-9]{32}\z/i', $accountId) === 1
            && is_string($bucket) && preg_match('/\A[a-z0-9][a-z0-9-]{1,61}[a-z0-9]\z/', $bucket) === 1
            && is_string($accessKeyId) && ctype_alnum($accessKeyId)
            && is_string($secretAccessKey) && trim($secretAccessKey) !== '';
    }

    public function upload(MediaAsset $asset): void
    {
        if (in_array($asset->provider, ['r2', 'cloudflare'], true)) {
            return;
        }
        if (! $this->configured()) {
            throw ValidationException::withMessages(['image' => 'Configura Cloudflare R2 antes de enviar fotografías.']);
        }

        $objectPath = $this->objectPath($asset->path);
        if ($objectPath === null) {
            throw ValidationException::withMessages(['image' => 'La fotografía no tiene una ubicación válida en la biblioteca.']);
        }

        $contents = Storage::disk('local')->get($asset->path);
        if ($contents === null) {
            throw ValidationException::withMessages(['image' => 'No se encontró la fotografía guardada en el servidor.']);
        }

        [$host, $requestPath] = $this->bucketEndpoint($objectPath);
        $headers = $this->signedHeaders('PUT', $host, $requestPath, [
            'Cache-Control' => 'public, max-age=86400',
            'Content-Type' => $asset->mime_type,
        ], $contents);

        $response = Http::connectTimeout(10)->timeout(60)->withoutRedirecting()
            ->withBody($contents, $asset->mime_type)->replaceHeaders($headers)
            ->put('https://'.$host.$requestPath);

        if (! $response->successful()) {
            throw ValidationException::withMessages(['image' => 'Cloudflare R2 no pudo recibir la fotografía. La copia local sigue disponible. Revisa la configuración y los permisos del bucket.']);
        }

        $asset->update([
            'provider' => 'r2',
            'cloudflare_id' => $asset->path,
            'cloudflare_url' => $this->publicOrigin().$objectPath,
        ]);
    }

    public function deliveryUrl(MediaAsset $asset): ?string
    {
        $url = $asset->cloudflare_url;

        return $asset->provider === 'r2' && $this->isHttpsUrl($url) ? $url : null;
    }

    public function isR2Image(MediaAsset $asset): bool
    {
        return $asset->provider === 'r2' && in_array($asset->mime_type, ['image/jpeg', 'image/png', 'image/webp'], true);
    }

    public function availableImageUrl(MediaAsset $asset): ?string
    {
        $origin = $this->publicOrigin();
        $objectPath = $this->objectPath($asset->cloudflare_id ?? $asset->path);
        if ($origin === null || $objectPath === null) {
            return null;
        }

        $host = parse_url($origin, PHP_URL_HOST);
        if (config('services.cloudflare_r2.optimize') && $host !== 'r2.dev' && ! str_ends_with($host, '.r2.dev')) {
            $optimizedUrl = $origin.'/cdn-cgi/image/width=1920,fit=scale-down,format=auto,onerror=redirect'.$objectPath;
            if ($this->respondsWithImage($optimizedUrl)) {
                return $optimizedUrl;
            }
        }

        $originalUrl = $origin.$objectPath;

        return $this->respondsWithImage($originalUrl) ? $originalUrl : null;
    }

    public function readImage(MediaAsset $asset): ?Response
    {
        if (! $this->isR2Image($asset) || ! $this->hasBucketCredentials()) {
            return null;
        }

        $objectPath = $this->objectPath($asset->cloudflare_id ?? $asset->path);
        if ($objectPath === null) {
            return null;
        }

        [$host, $requestPath] = $this->bucketEndpoint($objectPath);
        try {
            $response = Http::connectTimeout(2)->timeout(15)->withoutRedirecting()
                ->replaceHeaders($this->signedHeaders('GET', $host, $requestPath))
                ->get('https://'.$host.$requestPath);
        } catch (ConnectionException) {
            return null;
        }

        $contentType = strtolower(trim(explode(';', $response->header('Content-Type'), 2)[0]));

        return $response->ok() && $contentType === $asset->mime_type ? $response : null;
    }

    private function objectPath(string $path): ?string
    {
        $segments = explode('/', $path);
        if ($segments[0] !== 'site-media' || count($segments) < 2 || array_intersect(['', '.', '..'], $segments) !== []) {
            return null;
        }

        return '/'.implode('/', array_map('rawurlencode', $segments));
    }

    /** @return array{string, string} */
    private function bucketEndpoint(string $objectPath): array
    {
        return [strtolower(config('services.cloudflare_r2.account_id')).'.r2.cloudflarestorage.com', '/'.config('services.cloudflare_r2.bucket').$objectPath];
    }

    private function respondsWithImage(string $url): bool
    {
        return Cache::remember('r2-image-delivery:'.hash('sha256', $url), 60, function () use ($url): bool {
            try {
                $response = Http::connectTimeout(1)->timeout(2)->withoutRedirecting()->head($url);
            } catch (ConnectionException) {
                return false;
            }

            return $response->successful() && str_starts_with(strtolower($response->header('Content-Type')), 'image/');
        });
    }

    private function publicOrigin(): ?string
    {
        $url = config('services.cloudflare_r2.public_url');
        if (! $this->isHttpsUrl($url)) {
            return null;
        }

        $host = strtolower(parse_url($url, PHP_URL_HOST));
        if (! in_array(parse_url($url, PHP_URL_PATH), [null, '/'], true) || parse_url($url, PHP_URL_PORT) !== null
            || $host === 'r2.cloudflarestorage.com' || str_ends_with($host, '.r2.cloudflarestorage.com')) {
            return null;
        }

        return 'https://'.$host;
    }

    private function isHttpsUrl(mixed $url): bool
    {
        return is_string($url) && filter_var($url, FILTER_VALIDATE_URL) !== false
            && parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_USER) === null
            && parse_url($url, PHP_URL_QUERY) === null && parse_url($url, PHP_URL_FRAGMENT) === null;
    }

    /**
     * @param  array<string, string>  $additionalHeaders
     * @return array<string, string>
     */
    private function signedHeaders(string $method, string $host, string $path, array $additionalHeaders = [], string $contents = ''): array
    {
        $timestamp = now('UTC')->format('Ymd\THis\Z');
        $date = substr($timestamp, 0, 8);
        $payloadHash = hash('sha256', $contents);
        $headers = [
            ...$additionalHeaders,
            'Host' => $host,
            'X-Amz-Content-Sha256' => $payloadHash,
            'X-Amz-Date' => $timestamp,
        ];
        ksort($headers, SORT_STRING);

        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= strtolower($name).':'.$value."\n";
        }
        $signedHeaders = strtolower(implode(';', array_keys($headers)));
        $canonicalRequest = implode("\n", [$method, $path, '', $canonicalHeaders, $signedHeaders, $payloadHash]);

        $scope = $date.'/auto/s3/aws4_request';
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $timestamp, $scope, hash('sha256', $canonicalRequest)]);
        $signingKey = 'AWS4'.config('services.cloudflare_r2.secret_access_key');
        foreach ([$date, 'auto', 's3', 'aws4_request'] as $part) {
            $signingKey = hash_hmac('sha256', $part, $signingKey, true);
        }
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);
        $credential = config('services.cloudflare_r2.access_key_id').'/'.$scope;
        $headers['Authorization'] = "AWS4-HMAC-SHA256 Credential={$credential}, SignedHeaders={$signedHeaders}, Signature={$signature}";

        return $headers;
    }
}
