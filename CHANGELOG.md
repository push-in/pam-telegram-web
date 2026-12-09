# Changelog

## 0.4.0 - Unreleased

Security fixes for files received from other people (versions 0.2.0 to 0.3.1 are affected).

- `downloadMedia()` / `Message::download()` write the file to a temporary file a chunk at a time. Before, the whole file was kept in memory, so anyone who could message the account could end the process with a file larger than about half the `memory_limit`.
- `maxDownloadBytes` defaults to a quarter of the `memory_limit` (at most 100 MB, the old default; 100 MB with no limit). An empty or oversized chunk from the page ends the download with an error.
- Breaking: `DownloadedFile::saveTo()` takes an existing directory and names the file `{chatId}_{messageId}_{random}.{ext}`, with the extension from an allow-list of MIME types. The sender's name, sanitized, needs `keepSenderName: true`. To save under a chosen path, use the new `saveAs()`.
- `saveTo()` and `saveAs()` never replace an existing file and never follow a symlink, even a dangling one. Before, a sender could overwrite a file of the app with the same name.
- `DownloadedFile::$contents` is read from the temporary file on access. `DownloadedFile` is no longer `readonly`, and its constructor takes a stream and a size.
- The two-step verification password no longer appears in exception traces: bridge call arguments are `#[\SensitiveParameter]`, and `submitPassword()` rethrows errors without the frames below it.
- Requires `pushinbr/pam-browser` ^1.0.4, which bounds DevTools messages by the `memory_limit` and closes Chrome after a fatal error.

## 0.3.1 - 2026-12-02

- Documentation links point to https://pamphp.com. No code changes.

## 0.3.0 - 2026-12-02

- `createGroup()`, `createChannel()`, `inviteLink()` and `deleteChat()`.
- `join()` with an invite link of a group you are already in returns its id instead of failing.
- `Message::$replyToId` (and `$id`) are Telegram's message ids for channels and supergroups too.
- Errors keep Telegram's text (e.g. `USER_ALREADY_PARTICIPANT`) without the JavaScript stack.
- `tests/integration/group.php`: an end-to-end run in a group with only you.

## 0.2.0 - 2026-12-02

- Photos, videos and files: `sendFile()`, `sendFileContents()`, `Message::replyWithFile()`, `downloadMedia()` / `Message::download()` with `DownloadedFile::saveTo()`. Files cross in 6 MB chunks.
- `Message` gains `mediaType` (`MediaType`), `fileName`, `mimeType`, `fileSize`, `replyToId`, `editDate`, and `edit()`, `delete()`, `forwardTo()`, `react()`.
- `editMessage()`, `deleteMessages()`, `forwardMessages()`, `react()`, `markAsRead()`, `sendChatAction()` (`ChatAction`).
- Groups and channels: `getMembers()`, `join()` (username, link or invite), `leave()`, `resolveUsername()`; `Chat` gains `sendFile()`, `markAsRead()`, `sendAction()`, `members()`, `leave()`.
- Events: `onMessageEdited`, `onMessagesDeleted`, `onError` (listener errors no longer end `run()` when it is registered).
- `sendMessage()` and `reply()` return the sent `Message`.
- Bridge calls run as jobs polled by PHP, so long uploads and downloads are no longer cut at the 30 s DevTools limit, and JavaScript errors surface as `TelegramWebException` with Telegram's error text.
- Breaking: `sendMessage()` options are `replyTo` (a message id), `silent` and `noWebpage`.

## 0.1.0 - 2026-12-02

First release.

- QR login rendered in the terminal, two-step password, persistent session directory.
- `getChats()`, `getMessages()`, `sendMessage()`, `getMe()`, `inputPeer()`, `logout()`.
- Events: `onQrCode`, `onPasswordRequired`, `onReady`, `onMessage` (with sender and chat names), `onLoggedOut`.
- `invoke()` for any Telegram API method through Telegram Web's connection.
- Desktop user agent in headless mode; `run()` stops cleanly on Ctrl+C / SIGTERM.
