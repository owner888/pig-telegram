<?php

declare(strict_types=1);

namespace PigTelegram\Test\Unit;

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionLoader;
use Pig\CodingAgent\Settings;
use PigTelegram\Inbox;
use RuntimeException;

final class InboxTest extends TestCase
{
    private string $root;
    private string $home;
    private Inbox $box;
    private array $base;
    private array $doc;
    private string $file;

    #[\Override]
    protected function setUp(): void
    {
        $this->home = getenv('HOME');
        putenv('HOME=' . $this->home . '/' . bin2hex(random_bytes(6)));
        $this->root = dirname(Inbox::configPath());
        $folder = "$this->root/data/123:abc/documents";
        mkdir($folder, 0700, true);
        file_put_contents(Inbox::configPath(), '{"botId":123,"userId":42}');
        chmod(Inbox::configPath(), 0600);
        $this->box = Inbox::open('123:abc');
        $this->base = [
            'message_id' => 17, 'date' => time(), 'chat' => ['id' => 42, 'type' => 'private'],
            'from' => ['id' => 42, 'is_bot' => false],
            'forward_origin' => ['sender_user' => ['id' => 333, 'first_name' => 'sensitive']],
        ];
        $this->doc = ['file_name' => '../../log.txt', 'file_id' => 'fileSecret', 'file_unique_id' => 'uidSecret', 'file_size' => 3];
        $this->file = "$folder/file_1.txt";
        file_put_contents($this->file, 'abc');
    }

    #[\Override]
    protected function tearDown(): void
    {
        ExtensionApi::useSettings(null);
        putenv('HOME=' . $this->home);
    }

    public function testPrivateSenderNotForwardedIdentityAndReplay(): void
    {
        $m = $this->base + ['text' => 'hello'];
        foreach ([
            ['chat' => ['id' => 42, 'type' => 'supergroup']],
            ['chat' => ['id' => 43, 'type' => 'private']],
            ['from' => ['id' => 43, 'is_bot' => false], 'forward_origin' => ['sender_user' => ['id' => 42]]],
            ['sender_chat' => ['id' => 42]], ['from' => ['id' => 42, 'is_bot' => true]],
            ['via_bot' => ['id' => 55]], ['date' => time() - 8 * 86400], ['message_id' => -1],
        ] as $change) {
            self::assertFalse($this->box->receive(['message' => $change + $m]));
        }
        self::assertFalse($this->box->receive(['edited_message' => $m]));
        self::assertSame([], $this->box->messages());
        self::assertTrue($this->box->receive(['message' => $m]));
        self::assertTrue($this->box->receive(['message' => ['text' => 'new'] + $m]));
        $rows = Inbox::open('123:abc')->messages();
        self::assertCount(1, $rows);
        self::assertSame('hello', $rows[0]['text']);
        self::assertTrue($rows[0]['forwarded']);
        self::assertStringNotContainsString('sensitive', json_encode($rows));
    }

    public function testDocumentAndPhotoArePrivateAndIdempotent(): void
    {
        $this->box->receive(['message' => $this->base + ['document' => $this->doc, 'caption' => "测试\ncaption"]]);
        $this->box->receive(['message' => ['message_id' => 18, 'media_group_id' => 'album',
            'photo' => [['file_id' => 'small'], $this->doc]] + $this->base]);
        $rows = $this->box->messages();
        self::assertSame([18, 17], array_column($rows, 'message_id'));
        self::assertSame("测试\ncaption", $this->box->messages(1, 18)[0]['text']);
        self::assertSame('album', $rows[0]['album']);
        self::assertStringNotContainsString('Secret', json_encode($rows));
        $load = function ($fileId): array {
            self::assertSame('fileSecret', $fileId);
            return ['file_path' => $this->file, 'file_unique_id' => 'uidSecret'];
        };
        $path = $this->box->download(17, $load);
        self::assertSame('17-attachment.txt', basename($path));
        self::assertStringNotContainsString('123:abc', $path);
        self::assertSame('abc', file_get_contents($path));
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame(0700, fileperms(dirname($path)) & 0777);
        self::assertSame($path, $this->box->download(17, fn () => self::fail('Duplicate download')));
        self::assertSame('18-attachment.jpg', basename($this->box->download(18, $load)));
        $meta = dirname($path) . '/17.json';
        $row = json_decode(file_get_contents($meta), true);
        $row['date'] -= 8 * 86400;
        file_put_contents($meta, json_encode($row));
        self::assertSame([], $this->box->messages(messageId: 17));
        $this->box->prune();
        self::assertFileDoesNotExist($path);
        self::assertFileDoesNotExist($meta);
        self::assertFileExists($this->file);
    }

    public function testUnsafeDownloadsAreRefusedWithoutPathDisclosure(): void
    {
        $this->box->receive(['message' => $this->base + ['document' => $this->doc]]);
        $this->box->receive(['message' => ['message_id' => 18, 'document' => ['file_size' => 120000000] + $this->doc] + $this->base]);
        $this->box->receive(['message' => ['message_id' => 19, 'text' => 'hello'] + $this->base]);
        $outside = "$this->root/data/123:abc/secret";
        file_put_contents($outside, 'xyz');
        symlink($outside, $this->file . '.link');
        file_put_contents($this->file . '.bad', 'size');
        $good = ['file_path' => $this->file, 'file_unique_id' => 'uidSecret'];
        foreach ([$outside, $this->file . '.link', '/etc/passwd', $this->file . '.bad', 'relative', null, "foo\0bar"] as $path) {
            try {
                $this->box->download(17, fn () => ['file_path' => $path] + $good);
                self::fail('Untrusted file accepted.');
            } catch (RuntimeException $e) {
                self::assertStringNotContainsString('123:abc', $e->getMessage());
            }
        }
        foreach ([0, 18, 19, 23] as $id) {
            try {
                $this->box->download($id, fn () => self::fail('Unexpected request'));
                self::fail('Unknown or oversized file accepted.');
            } catch (RuntimeException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
        $this->expectException(RuntimeException::class);
        $this->box->download(17, fn () => ['file_unique_id' => 'wrong'] + $good);
    }

    public function testOwnerChangeAndBotMismatch(): void
    {
        $this->box->receive(['message' => $this->base + ['text' => 'private']]);
        file_put_contents(Inbox::configPath(), '{"botId":123,"userId":43}');
        self::assertSame([], Inbox::open('123:abc')->messages());
        $this->expectException(RuntimeException::class);
        Inbox::open('456:abc');
    }

    public function testRealExtensionToolsWithOptIn(): void
    {
        $this->box->receive(['message' => $this->base + ['document' => $this->doc, 'caption' => str_repeat('测', 650)]]);
        $path = $this->box->download(17, fn () => ['file_path' => $this->file, 'file_unique_id' => 'uidSecret']);
        ExtensionApi::useSettings(Settings::inMemory(['telegram' => ['botToken' => '123:abc', 'chatId' => '-123']]));
        $root = dirname(__DIR__, 2);
        [$loaded, $errors] = ExtensionLoader::load($root, cliPaths: [$root . '/extensions/pig-telegram.php'], discover: false);
        self::assertSame([], $errors);
        $tools = array_column(array_values($loaded)[0]->api->tools(), null, 'name');
        $list = $tools['telegram_inbox']->execute;
        $preview = $list('test', [])->content[0]->text;
        self::assertStringContainsString('truncated', $preview);
        self::assertStringNotContainsString('Secret', $preview);
        $args = ['message_id' => 17];
        self::assertStringContainsString(str_repeat('测', 650), $list('test', $args)->content[0]->text);
        self::assertStringContainsString($path, ($tools['telegram_download']->execute)('test', $args, null)->content[0]->text);
    }
}
