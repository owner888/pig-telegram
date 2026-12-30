<?php

declare(strict_types=1);

namespace PigTelegram;

use Closure;
use RuntimeException;

/**
 * One private chat. The existing, sole update consumer writes before advancing its
 * cursor. Pig reads on demand; neither a second getUpdates nor a model turn here.
 */
final class Inbox
{
    private const int MAX_BYTES = 100 * 1024 * 1024;
    private const int TTL = 7 * 86400;
    private const int MAX_MESSAGES = 500;

    private function __construct(
        private readonly int $owner,
        private readonly string $dir,
        private readonly string $botDir,
    ) {
    }

    public static function configPath(): string
    {
        $home = getenv('HOME');
        if (!$home || $home[0] !== '/') {
            throw new RuntimeException('Missing HOME for Telegram inbox.');
        }

        return $home . '/.config/telegram-bot-api/inbox.json';
    }

    public static function open(#[\SensitiveParameter] string $token): self
    {
        $path = self::configPath();
        if (is_link($path) || !is_file($path) || (fileperms($path) & 0777) !== 0600) {
            throw new RuntimeException('Telegram inbox requires a private inbox.json (0600).');
        }
        $config = json_decode((string) @file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $owner = $config['userId'] ?? null;
        if (!is_int($owner) || $owner < 1 || !preg_match('/\A([1-9]\d*):[A-Za-z0-9_-]+\z/', $token, $match)
            || (string) ($config['botId'] ?? '') !== $match[1]) {
            throw new RuntimeException('Invalid Telegram inbox owner or bot mismatch.');
        }
        $root = dirname($path);
        $dir = $root . '/inbox/' . hash('sha256', "$match[1]:$owner");
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create Telegram inbox.');
        }
        foreach ([dirname($dir), $dir] as $folder) {
            if (is_link($folder) || (fileperms($folder) & 0777) !== 0700) {
                throw new RuntimeException('Telegram inbox directories must be private (0700).');
            }
        }

        return new self($owner, $dir, $root . '/data/' . $token);
    }

    /** Only the actual sender matters, never forward_origin or the quoted message. */
    public function receive(array $update): bool
    {
        $m = $update['message'] ?? null;
        if (!is_array($m) || ($m['chat']['type'] ?? '') !== 'private'
            || ($m['chat']['id'] ?? null) !== $this->owner || ($m['from']['id'] ?? null) !== $this->owner
            || ($m['from']['is_bot'] ?? null) !== false || isset($m['sender_chat']) || isset($m['via_bot'])
            || !is_int($m['message_id'] ?? null) || $m['message_id'] < 1
            || !is_int($m['date'] ?? null) || $m['date'] < time() - self::TTL || $m['date'] > time() + 60) {
            return false;
        }

        $id = $m['message_id'];
        $entry = ['message_id' => $id, 'date' => $m['date'], 'forwarded' => isset($m['forward_origin'])];
        $text = $m['text'] ?? $m['caption'] ?? '';
        if (is_string($text) && $text !== '') {
            $entry['text'] = mb_substr($text, 0, 4096);
        }
        foreach (['document', 'photo', 'video', 'audio', 'voice', 'video_note'] as $type) {
            $file = $m[$type] ?? null;
            if (!is_array($file) || !$file) {
                continue;
            }
            if ($type === 'photo') {
                $file = end($file);
            }
            if (!is_string($file['file_id'] ?? null) || $file['file_id'] === '') {
                continue;
            }
            $entry['type'] = $type;
            $entry['file_id'] = $file['file_id'];
            $entry['file_unique_id'] = $file['file_unique_id'] ?? null;
            $entry['name'] = mb_substr((string) ($file['file_name'] ?? $type), 0, 200);
            $entry['bytes'] = $file['file_size'] ?? null;
            if (isset($m['media_group_id'])) {
                $entry['album'] = $m['media_group_id'];
            }
            break;
        }
        if (!isset($entry['text']) && !isset($entry['file_id'])) {
            return false;
        }

        $path = "$this->dir/$id.json";
        if (!is_file($path)) {
            $data = json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $tmp = $this->temporary();
            try {
                if (@file_put_contents($tmp, $data) !== strlen($data) || !@rename($tmp, $path)) {
                    throw new RuntimeException('Telegram inbox write failed.');
                }
            } finally {
                @unlink($tmp);
            }
        }

        return true;
    }

    /** @return list<int> Newest first. */
    private function ids(): array
    {
        $ids = [];
        foreach (scandir($this->dir, SCANDIR_SORT_NONE) as $file) {
            if (preg_match('/\A([1-9]\d*)\.json\z/', $file, $match)) {
                $ids[] = (int) $match[1];
            }
        }
        rsort($ids, SORT_NUMERIC);

        return $ids;
    }

    public function prune(): void
    {
        foreach (glob("$this->dir/.incoming-*") ?: [] as $partial) {
            if (@filemtime($partial) < time() - 3600) {
                @unlink($partial);
            }
        }
        foreach ($this->ids() as $index => $id) {
            if ($index >= self::MAX_MESSAGES || @filemtime("$this->dir/$id.json") < time() - self::TTL || $this->entry($id) === null) {
                @unlink("$this->dir/$id.json");
                foreach (glob("$this->dir/$id-attachment.*") ?: [] as $copy) {
                    @unlink($copy);
                }
            }
        }
    }

    private function entry(int $id): ?array
    {
        $path = "$this->dir/$id.json";
        if ($id < 1 || is_link($path) || !is_file($path)) {
            return null;
        }
        $row = json_decode((string) @file_get_contents($path), true);

        return ($row['message_id'] ?? null) === $id && ($row['date'] ?? 0) >= time() - self::TTL ? $row : null;
    }

    public function messages(int $limit = 10, ?int $before = null, ?int $messageId = null): array
    {
        $rows = [];
        foreach ($messageId === null ? $this->ids() : [$messageId] as $id) {
            if ($before !== null && $id >= $before) {
                continue;
            }
            $row = $this->entry($id);
            if ($row === null) {
                continue;
            }
            unset($row['file_id'], $row['file_unique_id']);
            $row['date'] = gmdate('c', $row['date']);
            if ($messageId === null && mb_strlen($row['text'] ?? '') > 400) {
                $row['text'] = mb_substr($row['text'], 0, 400);
                $row['truncated'] = true;
            }
            $rows[] = $row;
            if (count($rows) >= min(20, $limit)) {
                break;
            }
        }

        return $rows;
    }

    private function temporary(): string
    {
        $tmp = @tempnam($this->dir, '.incoming-');
        if (!$tmp || dirname($tmp) !== realpath($this->dir) || !@chmod($tmp, 0600)) {
            if ($tmp) {
                @unlink($tmp);
            }
            throw new RuntimeException('Cannot create private inbox file.');
        }

        return $tmp;
    }

    /** @param Closure(string):array $getFile Returns a trusted local Bot API getFile result. */
    public function download(int $id, Closure $getFile): string
    {
        $row = $this->entry($id);
        if (!isset($row['file_id'])) {
            throw new RuntimeException('No attachment for this private inbox message.');
        }
        $size = $row['bytes'] ?? null;
        if (!is_int($size) || $size < 0 || $size > self::MAX_BYTES) {
            throw new RuntimeException('Attachment size unknown or over 100 MiB.');
        }
        $suffix = match ($row['type']) {
            'photo' => 'jpg', 'video', 'video_note' => 'mp4', 'voice' => 'ogg',
            default => strtolower(pathinfo($row['name'], PATHINFO_EXTENSION)),
        };
        if (!in_array($suffix, ['txt', 'log', 'zip', 'agc', 'json', 'csv', 'xml', 'gz', 'jpg', 'jpeg',
            'png', 'webp', 'gif', 'mp4', 'mov', 'webm', 'mkv', 'ogg', 'mp3', 'm4a', 'pdf'], true)) {
            $suffix = 'bin';
        }
        $target = "$this->dir/$id-attachment.$suffix";
        if (!is_link($target) && is_file($target) && filesize($target) === $size) {
            return $target;
        }

        $result = $getFile($row['file_id']);
        // --local paths contain the bot token. Never return them, even on error.
        $path = $result['file_path'] ?? null;
        $root = @realpath($this->botDir);
        $source = is_string($path) && str_starts_with($path, '/') && !str_contains($path, "\0") ? @realpath($path) : false;
        if (!is_string($row['file_unique_id'] ?? null) || ($result['file_unique_id'] ?? null) !== $row['file_unique_id']
            || !$root || !$source || !str_starts_with($source, $root . '/')
            || !preg_match('~\A(?:documents|photos|videos|music|voice|voice_notes|video_notes|animations)/[^/]+\z~', substr($source, strlen($root) + 1))
            || is_link($path) || !@is_file($source) || @filesize($source) !== $size) {
            throw new RuntimeException('Invalid local Telegram file location or size.');
        }

        $tmp = $this->temporary();
        try {
            $in = @fopen($source, 'rb');
            $out = @fopen($tmp, 'wb');
            if (!$in || !$out || @stream_copy_to_stream($in, $out, $size + 1) !== $size
                || !@fflush($out) || !@rename($tmp, $target)) {
                throw new RuntimeException('Cannot copy Telegram attachment.');
            }
        } finally {
            @unlink($tmp);
        }

        return $target;
    }
}
