<?php

declare(strict_types=1);

use Pig\Agent\AgentToolResult;
use Pig\Ai\Http\HttpClient;
use Pig\Ai\TextContent;
use Pig\Async\AbortSignal;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ToolDefinition;
use PigTelegram\Telegram;

/*
 * pig-telegram — `telegram_send`: a message, a file up to 2 GB, or both, to the one chat set in
 * settings, through a local Telegram Bot API server. No confirmation: the chat is fixed, and that
 * is the whole of what the tool can reach.
 *
 * Settings (`~/.pig/agent/settings.json`, or a project's `.pig/settings.json`):
 *
 *     "telegram": {"botToken": "123456:ABC…", "chatId": "-1001234567890", "apiUrl": "http://127.0.0.1:8081"}
 *
 * `apiUrl` is optional; 8081 is `telegram-bot-api`'s own default port.
 *
 * A package installed from git is not run through Composer, so nothing autoloads its classes;
 * this registers the loader for the package's own namespace, once.
 */
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'PigTelegram\\')) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 12)) . '.php';

        if (is_file($file)) {
            require_once $file;
        }
    }
});

return static function (ExtensionApi $pig): void {
    /** Seconds per step of a file send: the server answers only once Telegram has the whole file. */
    $fileTimeout = 3600.0;
    $textTimeout = 30.0;

    $telegram = static function (float $timeout) use ($pig): Telegram {
        $settings = $pig->getSettings()?->get('telegram');
        $settings = is_array($settings) ? $settings : [];
        $token = $settings['botToken'] ?? null;
        $chat = $settings['chatId'] ?? null;
        $url = $settings['apiUrl'] ?? 'http://127.0.0.1:8081';

        if (!is_string($token) || $token === '' || !(is_string($chat) || is_int($chat)) || (string) $chat === '') {
            throw new RuntimeException('Telegram is not set up: put "telegram": {"botToken": "…", "chatId": "…"} in ~/.pig/agent/settings.json');
        }

        if (!is_string($url) || $url === '') {
            throw new RuntimeException('telegram.apiUrl in settings must be a URL, such as http://127.0.0.1:8081');
        }

        return new Telegram(new HttpClient($timeout), $url, $token, (string) $chat);
    };

    $pig->registerTool(new ToolDefinition(
        name: 'telegram_send',
        label: 'Telegram',
        description: 'Send a message, a file (up to 2 GB, e.g. a built APK), or a file with a caption to the Telegram chat set up for this machine. '
            . 'The chat is fixed in settings; there is no recipient to choose.',
        parameters: [
            'type' => 'object',
            'properties' => [
                'text' => ['type' => 'string', 'description' => 'The message, or the caption when a file is sent'],
                'file' => ['type' => 'string', 'description' => 'Path of a file to send, relative to the working directory or absolute'],
            ],
        ],
        execute: static function (string $id, array $params, ?Closure $onUpdate, ExtensionContext $ctx, ?AbortSignal $signal) use ($telegram, $fileTimeout, $textTimeout): AgentToolResult {
            $text = trim((string) ($params['text'] ?? ''));
            $file = trim((string) ($params['file'] ?? ''));

            if ($text === '' && $file === '') {
                throw new InvalidArgumentException('Give text, file, or both');
            }

            if ($file === '') {
                $ids = $telegram($textTimeout)->sendText($text, $signal);

                return new AgentToolResult([new TextContent('Sent to Telegram.')], ['messageIds' => $ids]);
            }

            $path = match (true) {
                str_starts_with($file, '/') => $file,
                str_starts_with($file, '~/') => rtrim((string) getenv('HOME'), '/') . substr($file, 1),
                default => rtrim($ctx->cwd, '/') . '/' . $file,
            };
            $ids = $telegram($fileTimeout)->sendFile($path, $text, $signal);

            return new AgentToolResult([new TextContent('Sent ' . basename($path) . ' to Telegram.')], ['messageIds' => $ids]);
        },
        promptSnippet: 'Send a message or a file (up to 2 GB) to the configured Telegram chat',
    ));
};
