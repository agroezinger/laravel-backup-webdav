<?php

namespace Agroezinger\BackupWebdav;

use Agroezinger\BackupWebdav\Runs\Settings;
use DOMDocument;
use DOMElement;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Uploads a stream to a WebDAV server in parts of N MB (PUT), creating missing directories (MKCOL).
 * Plain HTTP via Laravel's client – no extra WebDAV library needed.
 */
final class WebdavUploader
{
    /** @param  array{url: string|null, username: string|null, password: string|null, directory: string|null, chunk_mb: int, timeout: int, retries?: int, retry_delay_ms?: int}  $config */
    public function __construct(private readonly array $config) {}

    /** From config/backup-webdav.php and the stored settings. */
    public static function fromConfig(): self
    {
        return new self(app(Settings::class)->webdav());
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

            $name = self::partName($fileName, $part);
            $this->put($directory, $name, $data);

            $uploaded[] = $name;
            $part++;
            unset($data);
        }

        return $uploaded;
    }

    public static function partName(string $fileName, int $part): string
    {
        return sprintf('%s.part%02d', $fileName, $part);
    }

    public function directory(): string
    {
        return trim((string) $this->config['directory'], '/');
    }

    public function chunkBytes(): int
    {
        return max(1, $this->config['chunk_mb']) * 1024 * 1024;
    }

    public function put(string $directory, string $name, string $data): void
    {
        $response = $this->client()->withBody($data, 'application/octet-stream')->put($this->url($directory.'/'.$name));
        if ($response->failed()) {
            throw new RuntimeException("WebDAV: upload of {$name} failed (HTTP {$response->status()})");
        }
    }

    /** Size of an uploaded file, 0 if it does not exist, null if the server does not tell. */
    public function size(string $directory, string $name): ?int
    {
        $url = $this->url($directory.'/'.$name);

        $head = $this->client()->head($url);
        if ($head->status() === 404) {
            return 0;
        }
        if ($head->successful() && (int) $head->header('Content-Length') > 0) {
            return (int) $head->header('Content-Length');
        }

        // Some servers and proxies drop the length of HEAD responses
        $propfind = $this->client()->withHeaders(['Depth' => '0'])->send('PROPFIND', $url);
        if ($propfind->status() === 404) {
            return 0;
        }

        return preg_match('~<(?:\w+:)?getcontentlength[^>]*>\s*(\d+)\s*<~i', $propfind->body(), $match) ? (int) $match[1] : null;
    }

    /** Create the directory segment by segment (MKCOL; 405 = already exists). */
    public function ensureDirectory(string $directory): void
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

    /**
     * Files directly in a directory (no subdirectories).
     *
     * @return array<string, int|null>|null name => bytes (null = not reported), null = the directory does not exist
     */
    public function files(string $directory): ?array
    {
        return $this->entries($directory)['files'] ?? null;
    }

    /**
     * Content of a directory, one level deep.
     *
     * @return array{files: array<string, int|null>, directories: list<string>}|null null = the directory does not exist
     */
    public function entries(string $directory): ?array
    {
        $response = $this->client()->withHeaders(['Depth' => '1'])
            ->withBody('<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/><d:getcontentlength/></d:prop></d:propfind>', 'application/xml')
            ->send('PROPFIND', $this->url($directory.'/'));
        if ($response->status() === 404) {
            return null;
        }

        $xml = new DOMDocument;
        if ($response->status() !== 207 || ! @$xml->loadXML($response->body(), LIBXML_NONET)) {
            throw new RuntimeException("WebDAV: could not list directory /{$directory} (HTTP {$response->status()})");
        }

        $files = $directories = [];
        /** @var DOMElement $entry */
        foreach ($xml->getElementsByTagNameNS('DAV:', 'response') as $entry) {
            $href = trim((string) $entry->getElementsByTagNameNS('DAV:', 'href')->item(0)?->textContent);
            if ($href === '') {
                continue;
            }
            $path = '/'.rtrim($href, '/');
            $name = rawurldecode(substr((string) strrchr($path, '/'), 1));
            if (str_ends_with($href, '/') || $entry->getElementsByTagNameNS('DAV:', 'collection')->length > 0) {
                // The directory itself is listed too
                if (! str_ends_with(rawurldecode($path), '/'.trim($directory, '/'))) {
                    $directories[] = $name;
                }

                continue;
            }
            $bytes = trim((string) $entry->getElementsByTagNameNS('DAV:', 'getcontentlength')->item(0)?->textContent);
            $files[$name] = ctype_digit($bytes) ? (int) $bytes : null;
        }

        return ['files' => $files, 'directories' => $directories];
    }

    /** Servers delete a directory with everything in it, so look first. */
    public function deleteDirectoryIfEmpty(string $parent, string $name): bool
    {
        if ($this->entries($parent.'/'.$name) !== ['files' => [], 'directories' => []]) {
            return false;
        }
        $this->delete($parent, $name);

        return true;
    }

    /** Move a file to another directory, replacing a file of the same name there. */
    public function move(string $from, string $to, string $name): void
    {
        // Only the path: behind a proxy the server may not recognise its own public address
        $destination = (string) parse_url($this->url($to.'/'.$name), PHP_URL_PATH);
        $response = $this->client()->withHeaders(['Destination' => $destination, 'Overwrite' => 'T'])->send('MOVE', $this->url($from.'/'.$name));
        // 207 = partly failed
        if (! in_array($response->status(), [200, 201, 204], true)) {
            throw new RuntimeException("WebDAV: could not move {$name} to /{$to} (HTTP {$response->status()})");
        }
    }

    public function delete(string $directory, string $name): void
    {
        $status = $this->client()->delete($this->url($directory.'/'.$name))->status();
        if (! in_array($status, [200, 202, 204, 404], true)) {
            throw new RuntimeException("WebDAV: could not delete /{$directory}/{$name} (HTTP {$status})");
        }
    }

    /**
     * Try everything that uploads and the rotation need, with a tiny file. Throws with the reason if something fails.
     */
    public function check(): void
    {
        $directory = $this->directory();
        $name = 'connection-test-'.bin2hex(random_bytes(4));
        $target = trim("{$directory}/{$name}.dir", '/');

        $this->ensureDirectory($target);
        try {
            $this->put($directory, $name, 'test');
            $this->move($directory, $target, $name);
            if (! array_key_exists($name, $this->files($target) ?? [])) {
                throw new RuntimeException('WebDAV: the moved test file is not in the new directory');
            }
            $this->delete($target, $name);
        } catch (Throwable $e) {
            foreach ([[$target, $name], [$directory, $name], [$directory, "{$name}.dir"]] as [$folder, $leftover]) {
                rescue(fn () => $this->delete($folder, $leftover), report: false);
            }

            throw $e;
        }
        $this->delete($directory, "{$name}.dir");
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
            ->retry(
                max(1, $this->config['retries'] ?? 3),
                $this->config['retry_delay_ms'] ?? 5000,
                // "Not found" or "already exists" is an answer, asking again only costs time
                fn (Throwable $e) => ! $e instanceof RequestException || ! $e->response->clientError()
                    || in_array($e->response->status(), [408, 423, 425, 429], true),
                throw: false,
            );
    }
}
