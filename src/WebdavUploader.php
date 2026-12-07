<?php

namespace Agroezinger\BackupWebdav;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Uploads a stream to a WebDAV server in parts of N MB (PUT), creating missing directories (MKCOL).
 * Plain HTTP via Laravel's client – no extra WebDAV library needed.
 */
final class WebdavUploader
{
    /** @param  array{url: string|null, username: string|null, password: string|null, directory: string|null, chunk_mb: int, timeout: int, retries?: int, retry_delay_ms?: int}  $config */
    public function __construct(private readonly array $config) {}

    public static function fromConfig(): self
    {
        return new self(config('backup-webdav.webdav'));
    }

    public function isConfigured(): bool
    {
        return filled($this->config['url']) && filled($this->config['username']);
    }

    /**
     * @param  resource  $stream
     * @return list<string> uploaded part names
     */
    public function upload($stream, string $fileName, ?string $subdirectory = null): array
    {
        $directory = trim((string) $this->config['directory'], '/');
        $directory = trim($directory.'/'.trim((string) $subdirectory, '/'), '/');
        $this->ensureDirectory($directory);

        $chunkBytes = max(1, $this->config['chunk_mb']) * 1024 * 1024;
        $uploaded = [];
        $part = 1;

        while (! feof($stream)) {
            $data = $this->read($stream, $chunkBytes);
            if ($data === '' && $part > 1) {
                break;
            }

            $name = sprintf('%s.part%02d', $fileName, $part);
            $response = $this->client()->withBody($data, 'application/octet-stream')->put($this->url($directory.'/'.$name));
            if ($response->failed()) {
                throw new RuntimeException("WebDAV: upload of {$name} failed (HTTP {$response->status()})");
            }

            $uploaded[] = $name;
            $part++;
            unset($data);
        }

        return $uploaded;
    }

    /** Create the directory segment by segment (MKCOL; 405 = already exists). */
    private function ensureDirectory(string $directory): void
    {
        $path = '';
        foreach (array_filter(explode('/', $directory)) as $segment) {
            $path .= '/'.$segment;
            $status = $this->client()->send('MKCOL', $this->url($path.'/'))->status();
            if (! in_array($status, [200, 201, 301, 405], true)) {
                throw new RuntimeException("WebDAV: could not create directory {$path} (HTTP {$status})");
            }
        }
    }

    /** @param resource $stream */
    private function read($stream, int $bytes): string
    {
        $data = '';
        while (($remaining = $bytes - strlen($data)) > 0 && ! feof($stream)) {
            $chunk = fread($stream, min(8 * 1024 * 1024, $remaining));
            if ($chunk === false) {
                throw new RuntimeException('Backup archive could not be read');
            }
            $data .= $chunk;
        }

        return $data;
    }

    private function url(string $path): string
    {
        $segments = array_map('rawurlencode', explode('/', ltrim($path, '/')));

        return rtrim((string) $this->config['url'], '/').'/'.implode('/', $segments);
    }

    private function client(): PendingRequest
    {
        return Http::withBasicAuth((string) $this->config['username'], (string) $this->config['password'])
            ->timeout($this->config['timeout'])
            ->retry(max(1, $this->config['retries'] ?? 3), $this->config['retry_delay_ms'] ?? 5000, throw: false);
    }
}
