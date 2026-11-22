# pig-telegram

给 pig 编程助手用的 Telegram：把消息、最大 2 GB 的文件（比如打好的 APK）或带说明的文件，经本地 Telegram Bot API 服务器发到一个固定的聊天。纯 PHP，没有 Composer 依赖。

[English](README.md)

## 安装

```bash
pig install git:github.com/owner888/pig-telegram
```

## 设置

公共的 `api.telegram.org` 只收 50 MB 以内的文件。本地 Bot API 服务器在 `--local` 模式下收到 2 GB，而且直接从磁盘读文件，所以这个包发文件只走本地服务器。

1. 用 [@BotFather](https://t.me/BotFather) 建一个 bot，把它拉进群。
2. 在 [my.telegram.org](https://my.telegram.org) 申请 `api_id` 和 `api_hash`。
3. 编译 [`telegram-bot-api`](https://github.com/tdlib/telegram-bot-api)（[编译说明](https://tdlib.github.io/telegram-bot-api/build.html)），在跑 pig 的那台机器上启动：

   ```bash
   telegram-bot-api --api-id=<api_id> --api-hash=<api_hash> --local
   ```

   它监听 `127.0.0.1:8081`。文件是服务器自己去读的，所以它看到的路径必须和 pig 一样——放进 Docker 的话，要把这些目录按同样的路径挂进去。
4. 把 bot 从公共服务器上退出一次：`curl https://api.telegram.org/bot<token>/logOut`。
5. 在 `~/.pig/agent/settings.json` 里写上 bot 和聊天：

   ```json
   {
     "telegram": {
       "botToken": "123456:ABC-DEF…",
       "chatId": "-1001234567890",
       "apiUrl": "http://127.0.0.1:8081"
     }
   }
   ```

   `apiUrl` 可省略，默认 `http://127.0.0.1:8081`。群的 id：有人在群里说过话后，在 `getUpdates` 里能看到：`curl http://127.0.0.1:8081/bot<token>/getUpdates`。

## 工具

| 工具 | 作用 |
| --- | --- |
| `telegram_send` | 把 `text`、`file` 或两者一起发到设置好的聊天。`file` 可以是相对工作目录的路径、绝对路径或 `~/…`；`text` 作为文件说明（超过 1024 字的说明会在文件后单独发一条消息）。超过 4000 字的消息会拆开发 |

不需要确认：聊天在设置里固定，工具只会往那里发。

服务器要等 Telegram 收完整个文件才回话，所以工具最多等一小时。这段时间里没等到回话、或者被你中止的文件，可能还在上传、稍后出现在群里；工具会这么告诉模型，模型就不会再发一次。Telegram 不支持断点续传：失败的文件要从头重发。

## 开发

测试跑在一个 pig 的检出上：

```bash
PIG_DIR=~/path/to/pig ~/path/to/pig/vendor/bin/phpunit -c phpunit.xml
```

`PIG_DIR` 默认是本包旁边的 `pig` 目录。

## 许可

MIT，见 [LICENSE](LICENSE)。
