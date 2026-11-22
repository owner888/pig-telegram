<?php

declare(strict_types=1);

namespace PigTelegram\Test\Unit;

use PHPUnit\Framework\TestCase;
use Pig\Ai\Http\HttpClient;
use Pig\Async\AbortController;
use Pig\Async\AbortError;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Extensions\ExtensionLoader;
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
        $replies = array_map(static function (array $answer): array {
            $body = (string) json_encode($answer);

            return ["HTTP/1.1 200 OK\r\ncontent-type: application/json\r\ncontent-length: " . strlen($body) . "\r\nconnection: close\r\n\r\n" . $body];
        }, $answers);

        $url = $this->server->startSequence($replies);

        return new Telegram(new HttpClient(5.0), $url, '123:abc', '-100777');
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

    public function testTheExtensionRegistersItsTool(): void
    {
        $root = dirname(__DIR__, 2);
        [$loaded, $errors] = ExtensionLoader::load($root, cliPaths: [$root . '/extensions/pig-telegram.php']);

        $this->assertSame([], $errors);
        $extension = array_values(array_filter($loaded, static fn ($e): bool => $e->name === 'pig-telegram'))[0] ?? null;
        $this->assertNotNull($extension);
        $this->assertSame(['telegram_send'], array_map(static fn ($tool): string => $tool->name, $extension->api->tools()));
    }
}
