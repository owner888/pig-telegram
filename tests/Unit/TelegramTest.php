<?php

declare(strict_types=1);

namespace PigTelegram\Test\Unit;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Http\HttpClient;
use Pig\Async\AbortController;
use Pig\Async\AbortError;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExtensionLoader;
use Pig\CodingAgent\Settings;
use Pig\Test\CannedServer;
use PigTelegram\Telegram;
use RuntimeException;

final class TelegramTest extends TestCase
{
    private CannedServer $server;

    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
        $this->server = new CannedServer();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->server->stop();
    }

    /** @param list<array<string, mixed>> $answers one Bot API answer per request */
    private function telegram(array $answers): Telegram
    {
        return new Telegram(new HttpClient(5.0), $this->endpoint($answers), '123:abc', '-100777');
    }

    private function endpoint(array $answers): string
    {
        $replies = array_map(static function (array $answer): array {
            $body = (string) json_encode($answer);

            return ["HTTP/1.1 200 OK\r\ncontent-type: application/json\r\ncontent-length: " . strlen($body) . "\r\nconnection: close\r\n\r\n" . $body];
        }, $answers);

        return $this->server->startSequence($replies);
    }

    /** @return list<array<string, mixed>> every request body the server got, in order */
    private function requests(): array
    {
        $bodies = [];

        foreach (preg_split('/(?=POST )/', $this->server->received(), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $request) {
            $body = substr((string) strstr($request, "\r\n\r\n"), 4);
            $bodies[] = (array) json_decode($body, true);
        }

        return $bodies;
    }

    public function testAMessageGoesToTheFixedChat(): void
    {
        $telegram = $this->telegram([['ok' => true, 'result' => ['message_id' => 7]]]);

        $this->assertSame([7], Async::run(static fn () => $telegram->sendText('build 42 is up')));
        $this->assertStringContainsString('POST /bot123:abc/sendMessage ', $this->server->receivedHead());
        $this->assertSame(['chat_id' => '-100777', 'text' => 'build 42 is up'], $this->server->receivedJson());
    }

    public function testALongMessageIsSplitUnderTelegramsLimit(): void
    {
        $telegram = $this->telegram([
            ['ok' => true, 'result' => ['message_id' => 1]],
            ['ok' => true, 'result' => ['message_id' => 2]],
        ]);

        $text = str_repeat('界', Telegram::MESSAGE_LIMIT + 10);

        $this->assertSame([1, 2], Async::run(static fn () => $telegram->sendText($text)));
        $requests = $this->requests();
        $this->assertCount(2, $requests);
        $this->assertSame(Telegram::MESSAGE_LIMIT, mb_strlen($requests[0]['text']));
        $this->assertSame(10, mb_strlen($requests[1]['text']));
    }

    public function testAFileGoesAsALocalPathWithItsCaption(): void
    {
        $apk = sys_get_temp_dir() . '/pig-telegram-' . bin2hex(random_bytes(3)) . '.apk';
        file_put_contents($apk, 'PK');

        try {
            $telegram = $this->telegram([['ok' => true, 'result' => ['message_id' => 9]]]);

            $this->assertSame([9], Async::run(static fn () => $telegram->sendFile($apk, 'v1.2.3')));
            $this->assertStringContainsString('/sendDocument ', $this->server->receivedHead());
            $this->assertSame(
                ['chat_id' => '-100777', 'document' => 'file://' . realpath($apk), 'caption' => 'v1.2.3'],
                $this->server->receivedJson(),
            );
        } finally {
            unlink($apk);
        }
    }

    public function testACaptionTooLongForTelegramFollowsTheFile(): void
    {
        $apk = sys_get_temp_dir() . '/pig-telegram-' . bin2hex(random_bytes(3)) . '.apk';
        file_put_contents($apk, 'PK');

        try {
            $telegram = $this->telegram([
                ['ok' => true, 'result' => ['message_id' => 1]],
                ['ok' => true, 'result' => ['message_id' => 2]],
            ]);
            $notes = str_repeat('n', Telegram::CAPTION_LIMIT + 1);

            $this->assertSame([1, 2], Async::run(static fn () => $telegram->sendFile($apk, $notes)));
            [$document, $message] = $this->requests();
            $this->assertArrayNotHasKey('caption', $document);
            $this->assertSame($notes, $message['text']);
        } finally {
            unlink($apk);
        }
    }

    public function testAMissingFileIsSaidBeforeAnythingIsSent(): void
    {
        $telegram = new Telegram(new HttpClient(5.0), 'http://127.0.0.1:9/', '123:abc', '-100777');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No such file: /nonexistent/app.apk');

        Async::run(static fn () => $telegram->sendFile('/nonexistent/app.apk'));
    }

    public function testTelegramsOwnRefusalIsWhatTheErrorSays(): void
    {
        $telegram = $this->telegram([['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found']]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Telegram sendMessage: Bad Request: chat not found');

        Async::run(static fn () => $telegram->sendText('hi'));
    }

    /** @param \Closure(string): mixed $send given the path of a throwaway APK */
    private static function withApk(\Closure $send): mixed
    {
        $apk = sys_get_temp_dir() . '/pig-telegram-' . bin2hex(random_bytes(3)) . '.apk';
        file_put_contents($apk, 'PK');

        try {
            return $send($apk);
        } finally {
            unlink($apk);
        }
    }

    public function testADocumentWithNoAnswerIsSaidToBeMaybeOnItsWay(): void
    {
        // The server takes the request and never answers: what a long upload looks like from here.
        $url = $this->server->start([], closeAfter: false);
        $telegram = new Telegram(new HttpClient(0.3), $url, '123:abc', '-100777');

        try {
            self::withApk(static fn (string $apk) => Async::run(static fn () => $telegram->sendFile($apk)));
            $this->fail('no answer is not success');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('may yet appear in the chat: do not send it again', $error->getMessage());
            $this->assertNotNull($error->getPrevious());
        }
    }

    public function testAStoppedDocumentStaysAnAbortAndSaysTheSame(): void
    {
        $url = $this->server->start([], closeAfter: false);
        $telegram = new Telegram(new HttpClient(5.0), $url, '123:abc', '-100777');
        $controller = new AbortController();

        try {
            self::withApk(static fn (string $apk) => Async::run(static function () use ($telegram, $apk, $controller) {
                Loop::get()->delay(0.2, static fn () => $controller->abort());

                return $telegram->sendFile($apk, '', $controller->signal);
            }));
            $this->fail('an abort is not success');
        } catch (AbortError $error) {
            $this->assertStringContainsString('do not send it again', $error->getMessage());
        }
    }

    public function testAServerThatIsNotRunningGotNothingAndSaysSo(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $telegram = new Telegram(new HttpClient(1.0), "http://{$address}/", '123:abc', '-100777');

        try {
            self::withApk(static fn (string $apk) => Async::run(static fn () => $telegram->sendFile($apk)));
            $this->fail('a refused connection is not success');
        } catch (RuntimeException $error) {
            $this->assertStringStartsWith('Cannot connect', $error->getMessage());
        }
    }

    public function testChangesAreSingleFixedChatRequestsWithVerifiedReplies(): void
    {
        $message = ['ok' => true, 'result' => ['message_id' => 42]];
        $url = $this->endpoint([$message, $message, $message, $message, $message, ['ok' => true, 'result' => true]]);
        ExtensionApi::useSettings(Settings::inMemory(['telegram' => [
            'chatId' => '-100777', 'botToken' => '123:abc', 'apiUrl' => $url,
        ]]));
        try {
            $tools = $this->tools();
            self::withApk(function (string $apk) use ($tools): void {
                $ctx = new ExtensionContext(dirname($apk));
                $signal = (new AbortController())->signal;
                $target = ['message_id' => 42];
                $runs = [
                    ['telegram_send', ['file' => basename($apk), 'text' => 'first']],
                    ['telegram_edit', $target + ['text' => '新消息']],
                    ['telegram_edit', $target + ['caption' => '版本说明']],
                    ['telegram_edit', $target + ['caption' => '']],
                    ['telegram_replace', $target + ['file' => basename($apk), 'caption' => 'v2']],
                    ['telegram_delete', $target],
                ];
                foreach ($runs as [$name, $params]) {
                    $result = Async::run(static fn () => ($tools[$name]->execute)('test', $params, $signal, null, $ctx));
                    $this->assertSame(['messageIds' => [42]], $result->details);
                    $this->assertStringContainsString('42', $result->content[0]->text);
                }

                preg_match_all('~POST /bot123:abc/(\w+) ~', $this->server->received(), $matches);
                $this->assertSame(['sendDocument', 'editMessageText', 'editMessageCaption', 'editMessageCaption',
                    'editMessageMedia', 'deleteMessage'], $matches[1]);
                $base = ['chat_id' => '-100777'] + $target;
                $file = 'file://' . realpath($apk);
                $this->assertSame([
                    ['chat_id' => '-100777', 'document' => $file, 'caption' => 'first'],
                    $base + ['text' => '新消息'],
                    $base + ['caption' => '版本说明'],
                    $base + ['caption' => ''],
                    $base + ['media' => ['type' => 'document', 'media' => $file, 'caption' => 'v2']],
                    $base,
                ], $this->requests());
            });
        } finally {
            ExtensionApi::useSettings(null);
        }
    }

    public function testRejectsNonLocalBotServerBeforeChangingMessages(): void
    {
        ExtensionApi::useSettings(Settings::inMemory(['telegram' => [
            'chatId' => '-100777', 'botToken' => '123:abc', 'apiUrl' => 'http://127.0.0.1:8081@other.invalid',
        ]]));
        try {
            $edit = $this->tools()['telegram_edit'];
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('local Bot API server');
            ($edit->execute)('test', ['message_id' => 42, 'text' => 'new'], null, null, new ExtensionContext(__DIR__));
        } finally {
            ExtensionApi::useSettings(null);
        }
    }

    public function testMaximumTextEditIsNotSplitLikeASend(): void
    {
        $client = $this->telegram([['ok' => true, 'result' => ['message_id' => 42]]]);
        $text = str_repeat('新', 4096);
        $this->assertSame(42, Async::run(static fn () => $client->editText(42, $text)));
        $this->assertSame($text, $this->server->receivedJson()['text']);
        $this->assertSame(1, $this->server->connections());
    }

    public function testInvalidEditsFailBeforeAnyRequest(): void
    {
        $client = new Telegram(new HttpClient(1.0), 'http://127.0.0.1:9/', '123:abc', '-100777');
        foreach ([
            'positive' => static fn () => $client->deleteMessage(0),
            'nonblank' => static fn () => $client->editText(1, '  '),
            '4096' => static fn () => $client->editText(1, str_repeat('文', 4097)),
            '1024' => static fn () => $client->editCaption(1, str_repeat('文', 1025)),
            'No such file' => static fn () => $client->replaceFile(1, '/nonexistent/app.apk', ''),
        ] as $reason => $action) {
            try {
                $action();
                $this->fail('Invalid edit accepted');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString((string) $reason, $e->getMessage());
            }
        }

        $edit = $this->tools()['telegram_edit'];
        foreach ([[], ['text' => 'a', 'caption' => 'b']] as $args) {
            try {
                ($edit->execute)('test', ['message_id' => 1] + $args, null, null, new ExtensionContext(__DIR__));
                $this->fail('Ambiguous edit accepted');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('exactly one', $e->getMessage());
            }
        }
    }

    public function testChangeNeedsExactConfirmationAndNeverFallsBackToSending(): void
    {
        $client = $this->telegram([
            ['ok' => true, 'result' => ['message_id' => 43]],
            ['ok' => true, 'result' => false],
            ['ok' => false, 'description' => 'message cannot be edited'],
        ]);
        foreach ([
            'requested message ID' => static fn () => $client->editText(42, 'new'),
            'deletion not confirmed' => static fn () => $client->deleteMessage(42),
            'cannot be edited' => static fn () => $client->editCaption(42, 'new'),
        ] as $reason => $change) {
            try {
                Async::run($change);
                $this->fail('Unconfirmed change accepted');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($reason, $e->getMessage());
            }
        }
        $this->assertCount(3, $this->requests());
        $this->assertStringNotContainsString('/send', $this->server->received());
    }

    public function testUnansweredReplacementIsNotRetried(): void
    {
        $url = $this->server->start([], closeAfter: false);
        $client = new Telegram(new HttpClient(0.3), $url, '123:abc', '-100777');

        try {
            self::withApk(static fn ($apk) => Async::run(static fn () => $client->replaceFile(42, $apk, 'new')));
            $this->fail('Timeout accepted as success');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Check the chat before retrying', $error->getMessage());
            $this->assertSame(1, substr_count($this->server->received(), 'POST '));
        }
    }

    private function tools(): array
    {
        $root = dirname(__DIR__, 2);
        [$loaded, $errors] = ExtensionLoader::load($root, cliPaths: [$root . '/extensions/pig-telegram.php'], discover: false);

        $this->assertSame([], $errors);
        $extension = array_values(array_filter($loaded, static fn ($e): bool => $e->name === 'pig-telegram'))[0] ?? null;
        $this->assertNotNull($extension);
        $tools = $extension->api->tools();

        return array_column($tools, null, 'name');
    }

    public function testTheExtensionRegistersOnlyFixedChatTools(): void
    {
        $tools = $this->tools();
        $this->assertSame(['telegram_send', 'telegram_edit', 'telegram_replace', 'telegram_delete'], array_keys($tools));
        foreach ($tools as $name => $tool) {
            $this->assertArrayNotHasKey('chat_id', $tool->parameters['properties']);
            if ($name !== 'telegram_send') {
                $this->assertTrue($tool->annotations['destructiveHint']);
                $this->assertContains('message_id', $tool->parameters['required']);
            }
        }
        $this->assertContains('caption', $tools['telegram_replace']->parameters['required']);
    }
}
