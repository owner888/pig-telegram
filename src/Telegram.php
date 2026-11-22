<?php

declare(strict_types=1);

namespace PigTelegram;

use Pig\Ai\Http\HttpTransport;
use Pig\Ai\Http\Request;
use Pig\Async\AbortSignal;
use RuntimeException;

/**
 * The two Bot API calls this package makes, to one chat: `sendMessage` and `sendDocument`.
 *
 * A file goes as a `file://` URI, which only a local Bot API server (`telegram-bot-api --local`)
 * takes: the server reads the file from its own disk, so a 2 GB APK never passes through PHP's
 * memory, and the public `api.telegram.org` (50 MB) is not what this is for.
 */
final class Telegram
{
    /** Telegram's limit for a message is 4096 characters; under it, so a split never lands on it. */
    public const int MESSAGE_LIMIT = 4000;

    /** Telegram's limit for a document's caption. */
    public const int CAPTION_LIMIT = 1024;

    /**
     * @param string $apiUrl the Bot API server, e.g. `http://127.0.0.1:8081`
     */
    public function __construct(
        private readonly HttpTransport $http,
        private readonly string $apiUrl,
        private readonly string $botToken,
        private readonly string $chatId,
    ) {
    }

    /**
     * Send $text, split into as many messages as it takes.
     *
     * @return list<int> the message ids
     */
    public function sendText(string $text, ?AbortSignal $signal = null): array
    {
        $ids = [];

        foreach (mb_str_split($text, self::MESSAGE_LIMIT) as $part) {
            $ids[] = $this->call('sendMessage', ['chat_id' => $this->chatId, 'text' => $part], $signal);
        }

        return $ids;
    }

    /**
     * Send the file at $path as a document. A caption that fits goes with it; a longer one is
     * sent as messages after it.
     *
     * @return list<int> the message ids, the document's first
     */
    public function sendFile(string $path, string $caption = '', ?AbortSignal $signal = null): array
    {
        $real = realpath($path);

        if ($real === false || !is_file($real)) {
            throw new RuntimeException("No such file: {$path}");
        }

        $fields = ['chat_id' => $this->chatId, 'document' => 'file://' . $real];
        $fits = mb_strlen($caption) <= self::CAPTION_LIMIT;

        if ($caption !== '' && $fits) {
            $fields['caption'] = $caption;
        }

        $ids = [$this->call('sendDocument', $fields, $signal)];

        if ($caption !== '' && !$fits) {
            array_push($ids, ...$this->sendText($caption, $signal));
        }

        return $ids;
    }

    /**
     * @param array<string, string> $fields
     * @return int the sent message's id
     */
    private function call(string $method, array $fields, ?AbortSignal $signal): int
    {
        $response = $this->http->send(new Request(
            'POST',
            rtrim($this->apiUrl, '/') . "/bot{$this->botToken}/{$method}",
            ['content-type' => 'application/json'],
            json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ), $signal);

        $body = $response->body->all();
        $answer = json_decode($body, true);

        if (!is_array($answer)) {
            throw new RuntimeException("Telegram {$method}: HTTP {$response->status}, not a Bot API answer: " . substr($body, 0, 200));
        }

        if (($answer['ok'] ?? false) !== true) {
            $description = is_string($answer['description'] ?? null) ? $answer['description'] : 'no description';

            throw new RuntimeException("Telegram {$method}: {$description}");
        }

        $id = $answer['result']['message_id'] ?? null;

        if (!is_int($id)) {
            throw new RuntimeException("Telegram {$method}: the answer has no message_id");
        }

        return $id;
    }
}
