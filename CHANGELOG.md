# Changelog

## 0.1.0 - 2026-12-02

First release.

- QR login rendered in the terminal, two-step password, persistent session directory.
- `getChats()`, `getMessages()`, `sendMessage()`, `getMe()`, `inputPeer()`, `logout()`.
- Events: `onQrCode`, `onPasswordRequired`, `onReady`, `onMessage` (with sender and chat names), `onLoggedOut`.
- `invoke()` for any Telegram API method through Telegram Web's connection.
- Desktop user agent in headless mode; `run()` stops cleanly on Ctrl+C / SIGTERM.
