<?php

namespace App\Services\Images;

use App\Exceptions\UnsafeUrlException;
use App\Services\Http\UrlSafetyValidator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SafeImageDownloader
{
    private const ALLOWED_CONTENT_TYPES = [
        'image/jpeg',
        'image/jpg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    public function __construct(private readonly UrlSafetyValidator $urlSafety) {}

    /**
     * Download an image from a public HTTP(S) URL while blocking private and
     * internal addresses (including on redirects) and enforcing size limits.
     *
     * @throws ImageDownloadException
     */
    public function download(string $url): DownloadedImage
    {
        $maxBytes = max(1024, (int) config('snapcode.images.max_bytes', 15 * 1024 * 1024));
        $timeout = max(1, (int) config('snapcode.images.download_timeout', 30));
        $connectTimeout = max(1, (int) config('snapcode.http.connect_timeout', 10));
        $maxAttempts = max(1, (int) config('snapcode.images.download_retries', 2));
        $maxRedirects = max(0, (int) config('snapcode.images.max_redirects', 3));
        $baseDelayMs = max(0, (int) config('snapcode.http.retry_delay_ms', 500));

        $currentUrl = trim($url);
        $redirects = 0;

        while (true) {
            try {
                $checked = $this->urlSafety->validate($currentUrl);
            } catch (UnsafeUrlException $e) {
                throw new ImageDownloadException('unsafe_url', $e->getMessage(), null, $e);
            }

            $response = $this->requestWithRetries($checked, $timeout, $connectTimeout, $maxAttempts, $baseDelayMs);
            $status = $response->status();

            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                $location = (string) ($response->header('Location') ?? '');
                if ($location === '') {
                    throw new ImageDownloadException('http_error', 'Redirect response without Location header.', $status);
                }

                if ($redirects >= $maxRedirects) {
                    throw new ImageDownloadException('too_many_redirects', 'Too many redirects while downloading the image.', $status);
                }

                $currentUrl = $this->resolveRedirect($currentUrl, $location);
                $redirects++;
                continue;
            }

            if ($status !== 200) {
                throw new ImageDownloadException('http_error', sprintf('Image download failed with HTTP %d.', $status), $status);
            }

            $rawType = explode(';', (string) ($response->header('Content-Type') ?? ''))[0];
            $contentType = strtolower(trim($rawType));

            if (
                $contentType !== ''
                && $contentType !== 'application/octet-stream'
                && ! in_array($contentType, self::ALLOWED_CONTENT_TYPES, true)
            ) {
                throw new ImageDownloadException('unexpected_content_type', 'Unexpected content type: '.$contentType, $status);
            }

            $contentLength = $response->header('Content-Length');
            if ($contentLength !== null && is_numeric($contentLength) && (int) $contentLength > $maxBytes) {
                throw new ImageDownloadException('too_large', 'Image exceeds the maximum allowed size.');
            }

            $body = $response->body();
            $size = strlen($body);

            if ($size === 0) {
                throw new ImageDownloadException('empty_response', 'Image response is empty.');
            }

            if ($size > $maxBytes) {
                throw new ImageDownloadException('too_large', 'Image exceeds the maximum allowed size.');
            }

            Log::info('Image downloaded', [
                'url' => $currentUrl,
                'bytes' => $size,
                'content_type' => $contentType ?: null,
            ]);

            return new DownloadedImage($body, $contentType ?: null, $currentUrl);
        }
    }

    /**
     * @param  array{url: string, scheme: string, host: string, port: int, ips: array<int, string>}  $checked
     */
    private function requestWithRetries(
        array $checked,
        int $timeout,
        int $connectTimeout,
        int $maxAttempts,
        int $baseDelayMs
    ): Response {
        $options = ['allow_redirects' => false];

        // Pin the validated IP for curl to reduce DNS rebinding risk.
        if (defined('CURLOPT_RESOLVE')) {
            $ip = null;
            foreach ($checked['ips'] as $candidate) {
                if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $ip = $candidate;
                    break;
                }
            }
            $ip ??= $checked['ips'][0] ?? null;

            if ($ip !== null) {
                $formattedIp = str_contains($ip, ':') ? '['.$ip.']' : $ip;
                $options['curl'] = [
                    CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $checked['host'], $checked['port'], $formattedIp)],
                ];
            }
        }

        $request = Http::withOptions($options)
            ->withHeaders([
                'Accept' => 'image/avif,image/webp,image/png,image/jpeg,image/*;q=0.8',
                'User-Agent' => (string) config('snapcode.open_facts.user_agent', 'SnapCode/1.0'),
            ])
            ->timeout($timeout)
            ->connectTimeout($connectTimeout);

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $response = $request->get($checked['url']);
            } catch (ConnectionException $e) {
                if ($attempt < $maxAttempts) {
                    $this->backoff($attempt, $baseDelayMs);
                    continue;
                }

                $message = strtolower($e->getMessage());
                $isTimeout = str_contains($message, 'timed out') || str_contains($message, 'timeout');

                Log::warning('Image download connection failed', [
                    'url' => $checked['url'],
                    'error' => $e->getMessage(),
                ]);

                throw new ImageDownloadException(
                    $isTimeout ? 'timeout' : 'network_error',
                    $isTimeout ? 'Image download timed out.' : 'Network error while downloading the image.',
                    null,
                    $e
                );
            }

            $status = $response->status();

            if (($status === 429 || $status >= 500) && $attempt < $maxAttempts) {
                $this->backoff($attempt, $baseDelayMs);
                continue;
            }

            return $response;
        }

        throw new ImageDownloadException('network_error', 'Image download failed.');
    }

    private function backoff(int $attempt, int $baseDelayMs): void
    {
        if ($baseDelayMs <= 0) {
            return;
        }

        usleep($baseDelayMs * (2 ** ($attempt - 1)) * 1000);
    }

    private function resolveRedirect(string $baseUrl, string $location): string
    {
        $location = trim($location);

        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }

        $parts = parse_url($baseUrl);
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        if (str_contains($host, ':')) {
            $host = '['.$host.']';
        }
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }

        if (str_starts_with($location, '/')) {
            return $scheme.'://'.$host.$port.$location;
        }

        $path = $parts['path'] ?? '/';
        $dir = rtrim(str_replace('\\', '/', dirname($path)), '/');

        return $scheme.'://'.$host.$port.($dir === '' ? '' : $dir).'/'.$location;
    }
}
