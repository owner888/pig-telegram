<?php

declare(strict_types=1);

namespace PigTelegram;

use Pig\Ai\Http\HttpTransport;
use Pig\Ai\Http\Request;
use Pig\Async\AbortError;
use Pig\Async\AbortSignal;
use Pig\Async\SocketError;
use RuntimeException;
use Throwable;

/**
 * Sends and single-message changes always use the same configured chat.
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
            $ids[] = $this->call('sendMessage', ['text' => $part], $signal);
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
        $fields = ['document' => self::document($path)];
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

    public function editText(int $messageId, string $text, ?AbortSignal $signal = null): int
    {
        if (trim($text) === '' || mb_strlen($text) > 4096) {
            throw new RuntimeException('Editing requires a single nonblank message of at most 4096 characters');
        }

        return $this->call('editMessageText', ['message_id' => $messageId, 'text' => $text], $signal);
    }

    public function editCaption(int $messageId, string $caption, ?AbortSignal $signal = null): int
    {
        self::checkCaption($caption);

        return $this->call('editMessageCaption', ['message_id' => $messageId, 'caption' => $caption], $signal);
    }

    // InputMediaDocument replaces the caption too. Never silently default it to empty.
    public function replaceFile(int $messageId, string $path, string $caption, ?AbortSignal $signal = null): int
    {
        self::checkCaption($caption);

        return $this->call('editMessageMedia', [
            'message_id' => $messageId,
            'media' => ['type' => 'document', 'media' => self::document($path), 'caption' => $caption],
        ], $signal);
    }

    public function deleteMessage(int $messageId, ?AbortSignal $signal = null): int
    {
        return $this->call('deleteMessage', ['message_id' => $messageId], $signal);
    }

    private static function checkCaption(string $caption): void
    {
        if (mb_strlen($caption) > self::CAPTION_LIMIT) {
            throw new RuntimeException('A caption must fit in 1024 characters; edits never send extra messages');
        }
    }

    private static function document(string $path): string
    {
        $real = realpath($path);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            throw new RuntimeException("No such file: {$path}");
        }

        return 'file://' . $real;
    }

    /** @param array<string, mixed> $fields */
    private function call(string $method, array $fields, ?AbortSignal $signal): int
    {
        $target = $fields['message_id'] ?? null;
        if ($target !== null && $target <= 0) {
            throw new RuntimeException('Use a positive Telegram message ID');
        }
        $fields = ['chat_id' => $this->chatId] + $fields;

        try {
            $response = $this->http->send(new Request(
                'POST',
                rtrim($this->apiUrl, '/') . "/bot{$this->botToken}/{$method}",
                ['content-type' => 'application/json'],
                json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ), $signal);

            $body = $response->body->all();
        } catch (Throwable $error) {
            throw self::lingering($method, $error);
        }
        $answer = json_decode($body, true);

        if (!is_array($answer)) {
            throw new RuntimeException("Telegram {$method}: HTTP {$response->status}, not a Bot API answer");
        }

        if (($answer['ok'] ?? false) !== true) {
            $description = is_string($answer['description'] ?? null) ? $answer['description'] : 'no description';

            throw new RuntimeException("Telegram {$method}: {$description}");
        }

        $id = $answer['result']['message_id'] ?? null;

        if ($method === 'deleteMessage') {
            if (($answer['result'] ?? null) !== true) {
                throw new RuntimeException('Telegram deleteMessage: deletion not confirmed');
            }

            return $target;
        }

        if ($target !== null && $id !== $target) {
            throw new RuntimeException("Telegram {$method}: could not confirm the requested message ID");
        }
        if (!is_int($id) || $id <= 0) {
            throw new RuntimeException("Telegram {$method}: the answer has no message_id");
        }

        return $id;
    }

    /**
     * A document whose request reached the server and got no answer — a timeout, a dropped
     * connection, the person pressing stop — is not a document that was not sent: the server goes
     * on uploading it, and it can still turn up in the chat. Said so, the model does not send it
     * again and leave two copies in the group. A server that could not be reached at all received
     * nothing, so that error is passed on as it is; an abort stays an `AbortError`.
     */
    private static function lingering(string $method, Throwable $error): Throwable
    {
        $unreached = $error instanceof SocketError && str_starts_with($error->getMessage(), 'Cannot connect');

        if ($unreached || $method === 'sendMessage') {
            return $error;
        }

        $message = "Telegram {$method}: no answer from the Bot API server. "
            . ($method === 'sendDocument'
                ? 'The server may still be uploading the file, and it may yet appear in the chat: do not send it again before checking the chat.'
                : 'The change may still take effect. Check the chat before retrying.');

        return $error instanceof AbortError ? new AbortError($message, 0, $error) : new RuntimeException($message, 0, $error);
    }
}
