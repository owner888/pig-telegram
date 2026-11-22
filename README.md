# pig-telegram

Telegram for the pig coding agent: send a message, a file up to 2 GB (a built APK, say), or a file with a caption to one fixed chat, through a local Telegram Bot API server. Pure PHP, no Composer dependencies.

[中文](README.zh-CN.md)

## Installation

```bash
pig install git:github.com/owner888/pig-telegram
```

## Setup

The public `api.telegram.org` takes files up to 50 MB. A local Bot API server in `--local` mode takes up to 2 GB and reads them straight from disk, so this package sends files only through one.

1. Create a bot with [@BotFather](https://t.me/BotFather) and add it to the group.
2. Get an `api_id` and `api_hash` at [my.telegram.org](https://my.telegram.org).
3. Build [`telegram-bot-api`](https://github.com/tdlib/telegram-bot-api) ([build instructions](https://tdlib.github.io/telegram-bot-api/build.html)) and run it on the machine pig runs on:

   ```bash
   telegram-bot-api --api-id=<api_id> --api-hash=<api_hash> --local
   ```

   It listens on `127.0.0.1:8081`. The file is read by the server, so it has to see the same paths pig does — run it in Docker only with those directories mounted at the same paths.
4. Move the bot off the public server once: `curl https://api.telegram.org/bot<token>/logOut`.
5. Put the bot and the chat in `~/.pig/agent/settings.json`:

   ```json
   {
     "telegram": {
       "botToken": "123456:ABC-DEF…",
       "chatId": "-1001234567890",
       "apiUrl": "http://127.0.0.1:8081"
     }
   }
   ```

   `apiUrl` is optional and defaults to `http://127.0.0.1:8081`. A group's id is in `getUpdates` after somebody writes in it: `curl http://127.0.0.1:8081/bot<token>/getUpdates`.

## Tool

| Tool | What it does |
| --- | --- |
| `telegram_send` | Sends `text`, `file`, or both to the configured chat. `file` is relative to the working directory, absolute, or `~/…`; `text` becomes its caption (a caption over 1024 characters follows as a message). A message over 4000 characters is split |

There is no confirmation: the chat is fixed in settings, and it is the only place the tool sends to.

The server answers a file only once Telegram has all of it, so the tool waits up to an hour. A file that gets no answer in that time, or that you stop, may still be uploading and turn up in the chat later; the tool says so, and the model does not send it again. Telegram does not resume an interrupted upload: a file that failed is sent again from the start.

## Development

The tests run against a pig checkout:

```bash
PIG_DIR=~/path/to/pig ~/path/to/pig/vendor/bin/phpunit -c phpunit.xml
```

`PIG_DIR` defaults to a `pig` directory next to this package.

## License

MIT — see [LICENSE](LICENSE).
