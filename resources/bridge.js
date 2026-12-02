// PAM Telegram Web bridge. Added with Page.addScriptOnNewDocument, so it runs on every load
// (including the reload after login) and installs itself once web.telegram.org/k is up.
// Talks to PHP through the `pamTelegramBridge` CDP binding: emit({type, payload}).
(function boot() {
    const rootScope = globalThis.rootScope;
    if (!rootScope || !rootScope.managers || !rootScope.managers.apiManager) {
        setTimeout(boot, 250);
        return;
    }
    if (globalThis.PamTelegram) {
        return;
    }

    const emit = (type, payload = {}) => {
        try {
            globalThis.pamTelegramBridge(JSON.stringify({ type, payload }));
        } catch (error) {
            // The binding disappears while the page unloads; nothing to report then.
        }
    };
    const managers = () => globalThis.rootScope.managers;
    const myId = () => Number(globalThis.rootScope.myId || 0);

    // ---- QR login --------------------------------------------------------------
    // The QR is drawn on a canvas as light modules on a dark card with a logo.
    // Export it as dark-on-light PNG with a quiet zone; PHP decodes the tg:// link.
    let lastQr = null;
    let qrTimer = null;
    let readySent = false;

    const exportQr = () => {
        const source = document.querySelector('[class*="qrContainer"] canvas, .qr-container canvas, .auth-image canvas');
        if (!source || !source.width) {
            return null;
        }
        const pad = Math.round(source.width / 10);
        const canvas = document.createElement('canvas');
        canvas.width = source.width + pad * 2;
        canvas.height = source.height + pad * 2;
        const context = canvas.getContext('2d');
        context.fillStyle = '#000';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.drawImage(source, pad, pad);
        context.globalCompositeOperation = 'difference';
        context.fillStyle = '#fff';
        context.fillRect(0, 0, canvas.width, canvas.height);

        return canvas.toDataURL('image/png').split(',')[1];
    };

    const ready = async () => {
        if (readySent) {
            return;
        }
        readySent = true;
        stopQr();
        let me = null;
        try {
            const users = await managers().apiManager.invokeApi('users.getUsers', { id: [{ _: 'inputUserSelf' }] });
            me = Array.isArray(users) ? users[0] : null;
        } catch (error) {
            // Ready is still true; getMe() can be retried from PHP.
        }
        emit('ready', { id: myId(), me: serialize(me) });
        listen();
    };

    let passwordSent = false;
    // The password page also holds hidden "stealthy" decoy inputs: pick the visible field.
    const passwordInput = () => {
        const auth = document.querySelector('#auth-pages');
        if (myId() > 0 || !auth || auth.offsetParent === null) {
            return null;
        }
        return [...auth.querySelectorAll('input[type="password"]')]
            .find((input) => !input.classList.contains('stealthy') && input.offsetParent !== null) || null;
    };
    const qrTick = () => {
        if (myId() > 0) {
            ready();
            return;
        }
        const png = exportQr();
        if (png && png !== lastQr) {
            lastQr = png;
            emit('qr', { png });
        }
        // Accounts with two-step verification ask for the cloud password after the scan.
        if (!png && !passwordSent && passwordInput()) {
            passwordSent = true;
            emit('password_required', {});
        }
    };

    // Only polls while the login screen is visible: one cheap canvas read per second.
    const startQr = () => {
        if (!qrTimer) {
            qrTimer = setInterval(qrTick, 1000);
            qrTick();
        }
    };
    const stopQr = () => {
        if (qrTimer) {
            clearInterval(qrTimer);
            qrTimer = null;
        }
    };

    // ---- Events after login -------------------------------------------------------
    let listening = false;
    const listen = () => {
        if (listening) {
            return;
        }
        listening = true;
        const rootScope = globalThis.rootScope;
        rootScope.addEventListener('history_multiappend', async (message) => {
            if (!message || message._ !== 'message') {
                return;
            }
            emit('message', {
                message: serialize(message),
                sender: await peerName(message.fromId),
                chat: await peerName(message.peerId),
            });
        });
        rootScope.addEventListener('connection_status_change', (status) => {
            emit('connection', { status: serialize(status) });
        });
        rootScope.addEventListener('logging_out', () => emit('logout', { reason: 'logging_out' }));
    };

    // Display name of a user (> 0) or a group/channel (< 0), from Telegram Web's cache.
    const peerName = async (peerId) => {
        try {
            if (!peerId) {
                return null;
            }
            if (peerId > 0) {
                const user = await managers().appUsersManager.getUser(peerId);
                return user ? [user.first_name, user.last_name].filter(Boolean).join(' ') || user.username || null : null;
            }
            const chat = await managers().appChatsManager.getChat(-peerId);
            return chat ? chat.title || null : null;
        } catch (error) {
            return null;
        }
    };

    // ---- Serialization ---------------------------------------------------------------
    // Telegram objects carry Uint8Array, BigInt and cyclic references; make them JSON-safe.
    const serialize = (value, depth = 0, seen = new WeakSet()) => {
        if (value === null || value === undefined) {
            return null;
        }
        if (typeof value === 'bigint') {
            return value.toString();
        }
        if (typeof value === 'number' || typeof value === 'string' || typeof value === 'boolean') {
            return value;
        }
        if (typeof value === 'function' || depth > 8) {
            return null;
        }
        if (value instanceof Uint8Array || value instanceof ArrayBuffer) {
            const bytes = value instanceof Uint8Array ? value : new Uint8Array(value);
            return { _: 'bytes', base64: btoa(String.fromCharCode(...bytes.slice(0, 65536))) };
        }
        if (typeof value !== 'object' || seen.has(value)) {
            return null;
        }
        seen.add(value);
        if (Array.isArray(value)) {
            return value.slice(0, 1000).map((item) => serialize(item, depth + 1, seen));
        }
        const result = {};
        for (const key of Object.keys(value)) {
            if (key.startsWith('$') || key === 'promise') {
                continue;
            }
            result[key] = serialize(value[key], depth + 1, seen);
        }
        return result;
    };

    // PHP sends `{"$bytes": "<base64>"}` for byte fields and `{"$long": "123"}` for int64.
    const revive = (value) => {
        if (Array.isArray(value)) {
            return value.map(revive);
        }
        if (value && typeof value === 'object') {
            if (typeof value.$bytes === 'string') {
                return Uint8Array.from(atob(value.$bytes), (c) => c.charCodeAt(0));
            }
            if (typeof value.$long === 'string') {
                return value.$long;
            }
            const result = {};
            for (const key of Object.keys(value)) {
                result[key] = revive(value[key]);
            }
            return result;
        }
        return value;
    };

    // ---- API exposed to PHP ------------------------------------------------------------
    globalThis.PamTelegram = {
        state: () => ({ myId: myId(), loginScreen: !!exportQr() }),

        /** Any MTProto method, e.g. invoke('messages.getDialogs', {...}). */
        invoke: async (method, params) =>
            serialize(await managers().apiManager.invokeApi(method, revive(params || {}))),

        /** InputPeer for a peer id the web client already knows (users > 0, chats < 0). */
        inputPeer: async (peerId) => serialize(await managers().appPeersManager.getInputPeerById(peerId)),

        sendText: async (peerId, text, options) => {
            await managers().appMessagesManager.sendText({ peerId, text, ...(options || {}) });
            return true;
        },

        submitPassword: async (password) => {
            const input = passwordInput();
            if (!input) {
                throw new Error('The password screen is not open.');
            }
            input.focus();
            input.value = password;
            input.dispatchEvent(new Event('input', { bubbles: true }));
            const button = [...document.querySelectorAll('button.btn-primary')].find((b) => b.offsetParent !== null);
            if (button) {
                button.click();
            } else {
                input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', code: 'Enter', keyCode: 13, bubbles: true }));
            }
            passwordSent = false;
            return true;
        },

        logout: async () => {
            await managers().apiManager.logOut();
            return true;
        },
    };

    rootScope.addEventListener('user_auth', () => setTimeout(ready, 0));
    emit('installed', {});
    if (myId() > 0) {
        ready();
    } else {
        startQr();
    }
})();
