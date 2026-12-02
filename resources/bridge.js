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
    // Telegram Web rejects with {type: 'MESSAGE_ID_INVALID'} objects rather than Errors.
    const errorText = (error) => (error && (error.message || error.type || error.description)) || String(error);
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
        rootScope.addEventListener('message_edit', async ({ message }) => {
            if (!message || message._ !== 'message') {
                return;
            }
            emit('message_edited', {
                message: serialize(message),
                sender: await peerName(message.fromId),
                chat: await peerName(message.peerId),
            });
        });
        rootScope.addEventListener('history_delete', async ({ peerId, msgs }) => {
            const ids = [];
            for (const mid of msgs || []) {
                ids.push(await toId(mid));
            }
            emit('messages_deleted', { chatId: peerId, ids });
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

    // ---- Message ids -------------------------------------------------------------------
    // PHP uses Telegram's message ids; Telegram Web keys channel messages by a local "mid".
    const isChannel = async (peerId) => peerId < 0 && !!(await managers().appPeersManager.isChannel(peerId));
    const toMid = async (peerId, id) =>
        managers().appMessagesIdsManager.generateMessageId(id, (await isChannel(peerId)) ? -peerId : undefined);
    const toId = async (mid) => (await managers().appMessagesIdsManager.getMessageIdInfo(mid, 1)).messageId;
    const findMessage = async (peerId, id) => {
        const mid = await toMid(peerId, id);
        let message = await managers().appMessagesManager.getMessageByPeer(peerId, mid);
        if (!message || message.deleted) {
            const reloaded = await managers().appMessagesManager.reloadMessages(peerId, [mid]);
            message = Array.isArray(reloaded) ? reloaded[0] : reloaded;
        }
        if (!message || message._ !== 'message') {
            throw new Error(`Message ${id} was not found in chat ${peerId}.`);
        }
        return message;
    };
    const sendingOptions = async (peerId, options = {}) => {
        const result = {};
        if (options.replyTo) {
            result.replyToMsgId = await toMid(peerId, options.replyTo);
        }
        if (options.silent) {
            result.silent = true;
        }
        if (options.noWebpage) {
            result.noWebPage = true;
        }
        return result;
    };

    // Messages leave as temporary ones; `message_sent` tells their final id once the server has them.
    const sentLog = [];
    const sentWaiters = new Set();
    rootScope.addEventListener('message_sent', (event) => {
        sentLog.push(event);
        sentLog.length > 50 && sentLog.shift();
        for (const waiter of sentWaiters) {
            waiter(event);
        }
    });
    const waitSent = (match, timeoutMs) => {
        const done = sentLog.find(match);
        if (done) {
            return Promise.resolve(done.message);
        }
        return new Promise((resolve) => {
            const timer = setTimeout(() => {
                sentWaiters.delete(waiter);
                resolve(null);
            }, timeoutMs);
            const waiter = (event) => {
                if (match(event)) {
                    clearTimeout(timer);
                    sentWaiters.delete(waiter);
                    resolve(event.message);
                }
            };
            sentWaiters.add(waiter);
        });
    };

    // ---- Files ------------------------------------------------------------------------
    // CDP messages are capped (16 MB), so files cross in base64 chunks kept here meanwhile.
    const buffers = new Map();
    const fromBase64 = async (base64) => new Uint8Array(await (await fetch('data:application/octet-stream;base64,' + base64)).arrayBuffer());
    const toBase64 = (blob) => new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(String(reader.result).split(',')[1] || '');
        reader.onerror = () => reject(reader.error);
        reader.readAsDataURL(blob);
    });
    const mediaInfo = (file, mime) => new Promise((resolve) => {
        if (/^image\/(jpeg|png|webp)$/.test(mime)) {
            createImageBitmap(file).then((bitmap) => {
                resolve({ isMedia: true, width: bitmap.width, height: bitmap.height });
                bitmap.close();
            }, () => resolve({}));
            return;
        }
        if (/^video\/(mp4|webm|quicktime)$/.test(mime)) {
            const url = URL.createObjectURL(file);
            const video = document.createElement('video');
            const finish = (info) => {
                URL.revokeObjectURL(url);
                video.removeAttribute('src');
                resolve(info);
            };
            video.preload = 'metadata';
            video.muted = true;
            video.onloadedmetadata = () => finish({
                isMedia: true,
                width: video.videoWidth,
                height: video.videoHeight,
                duration: Math.round(video.duration || 0),
            });
            video.onerror = () => finish({});
            setTimeout(() => finish({}), 10000);
            video.src = url;
            return;
        }
        resolve({});
    });
    const biggestPhotoSize = (photo) => (photo.sizes || [])
        .filter((size) => size.w && size.h && size._ !== 'photoStrippedSize' && size._ !== 'photoPathSize')
        .sort((a, b) => b.w * b.h - a.w * a.h)[0];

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

        /** Sends text; resolves with the sent message (null if it took longer than 15 s to confirm). */
        sendText: async (peerId, text, options) => {
            const since = Date.now();
            await managers().appMessagesManager.sendText({ peerId, text, ...(await sendingOptions(peerId, options || {})) });
            const sent = await waitSent((event) => event.message && event.message.peerId === peerId
                && event.message.message === text && event.message.date * 1000 >= since - 60000, 15000);
            return serialize(sent);
        },

        bufferAppend: async (key, base64) => {
            const chunks = buffers.get(key) || [];
            chunks.push(await fromBase64(base64));
            buffers.set(key, chunks);
            return true;
        },

        bufferDrop: (key) => buffers.delete(key),

        /** Sends a buffered file: photos and videos as media unless asDocument. Resolves when uploaded. */
        sendFile: async (peerId, key, name, mime, options, timeoutMs) => {
            const chunks = buffers.get(key);
            buffers.delete(key);
            if (!chunks) {
                throw new Error('The file was not uploaded to the page.');
            }
            options = options || {};
            const file = new File(chunks, name, { type: mime });
            const media = options.asDocument ? {} : await mediaInfo(file, mime);
            const result = await managers().appMessagesManager.sendFile({
                peerId,
                file,
                caption: options.caption || '',
                ...media,
                ...(await sendingOptions(peerId, options)),
            });
            const tempId = result && result.message ? result.message.mid : null;
            if (!tempId) {
                return null;
            }
            return serialize(await waitSent((event) => event.tempId === tempId, timeoutMs || 300000));
        },

        /** Downloads a message's photo or file into a buffer; PHP reads it with bufferRead(). */
        download: async (peerId, id, key, maxBytes) => {
            const message = await findMessage(peerId, id);
            const media = message.media || {};
            let target = null, thumb, name, mime, size;
            if (media._ === 'messageMediaPhoto' && media.photo) {
                target = media.photo;
                thumb = biggestPhotoSize(media.photo);
                name = `photo_${id}.jpg`;
                mime = 'image/jpeg';
                size = thumb ? thumb.size || 0 : 0;
            } else if (media._ === 'messageMediaDocument' && media.document) {
                target = media.document;
                const attribute = (media.document.attributes || []).find((a) => a._ === 'documentAttributeFilename');
                mime = media.document.mime_type || 'application/octet-stream';
                name = (attribute && attribute.file_name) || `file_${id}.${(mime.split('/')[1] || 'bin').split(';')[0]}`;
                size = Number(media.document.size || 0);
            }
            if (!target) {
                throw new Error('This message has no photo or file to download.');
            }
            if (size > maxBytes) {
                throw new Error(`The file has ${size} bytes, more than the ${maxBytes} allowed.`);
            }
            const blob = await managers().apiFileManager.downloadMedia({ media: target, thumb });
            if (blob.size > maxBytes) {
                throw new Error(`The file has ${blob.size} bytes, more than the ${maxBytes} allowed.`);
            }
            buffers.set(key, [blob]);
            return { name, mime: blob.type || mime, size: blob.size };
        },

        bufferRead: async (key, offset, length) => {
            const chunks = buffers.get(key);
            if (!chunks) {
                throw new Error('Nothing to read.');
            }
            return toBase64(new Blob(chunks).slice(offset, offset + length));
        },

        editMessage: async (peerId, id, text) => {
            await managers().appMessagesManager.editMessage(await findMessage(peerId, id), text);
            return true;
        },

        deleteMessages: async (peerId, ids, revoke) => {
            const mids = [];
            for (const id of ids) {
                mids.push(await toMid(peerId, id));
            }
            await managers().appMessagesManager.deleteMessages(peerId, mids, !!revoke);
            return true;
        },

        forwardMessages: async (fromPeerId, ids, toPeerId, options) => {
            const mids = [];
            for (const id of ids) {
                mids.push(await toMid(fromPeerId, id));
            }
            await managers().appMessagesManager.forwardMessages({
                peerId: toPeerId,
                fromPeerId,
                mids,
                ...(options && options.dropAuthor ? { dropAuthor: true } : {}),
                ...(options && options.silent ? { silent: true } : {}),
            });
            return true;
        },

        markAsRead: async (peerId) => {
            await managers().appMessagesManager.readHistory({ peerId, force: true });
            return true;
        },

        setTyping: async (peerId, action) => {
            await managers().appMessagesManager.setTyping(peerId, { _: action }, true);
            return true;
        },

        /** Resolves @username to a peer id (users > 0, groups and channels < 0). */
        resolveUsername: async (username) => {
            const peer = await managers().appUsersManager.resolveUsername(username);
            if (!peer) {
                return 0;
            }
            return peer._ === 'user' ? peer.id : -peer.id;
        },

        /** Joins a public group/channel (@username or t.me link) or an invite link (t.me/+hash). */
        join: async (target) => {
            const invite = /(?:t\.me\/\+|t\.me\/joinchat\/|tg:\/\/join\?invite=)([\w-]+)/.exec(target);
            if (invite) {
                let chatId;
                try {
                    chatId = await managers().appChatInvitesManager.importChatInvite(invite[1]);
                } catch (error) {
                    if (errorText(error) !== 'USER_ALREADY_PARTICIPANT') {
                        throw error;
                    }
                    const known = await managers().apiManager.invokeApi('messages.checkChatInvite', { hash: invite[1] });
                    chatId = known && known.chat ? known.chat.id : null;
                }
                if (typeof chatId !== 'number' && typeof chatId !== 'string') {
                    throw new Error('This invite needs a confirmation that only the Telegram app can show.');
                }
                return -Number(chatId);
            }
            const username = target.replace(/^(https?:\/\/)?(t\.me\/|telegram\.me\/)?@?/, '').split(/[/?#]/)[0];
            const peer = await managers().appUsersManager.resolveUsername(username);
            if (!peer || peer._ === 'user') {
                throw new Error(`@${username} is not a group or channel.`);
            }
            if (peer._ === 'channel' && peer.pFlags && peer.pFlags.left) {
                await managers().appChatsManager.joinChannel(peer.id);
            }
            return -peer.id;
        },

        /** Creates a supergroup (megagroup) or a broadcast channel; returns its peer id. */
        createChannel: async (title, about, megagroup, userIds) => {
            const channelId = await managers().appChatsManager.createChannel({
                title,
                about: about || '',
                ...(megagroup ? { megagroup: true } : { broadcast: true }),
            });
            if (userIds && userIds.length) {
                await managers().appChatsManager.inviteToChannel(channelId, userIds);
            }
            return -Number(channelId);
        },

        /** Deletes a group or channel you own, for everyone. */
        deleteChat: async (peerId) => {
            if (await isChannel(peerId)) {
                await managers().appChatsManager.deleteChannel(-peerId);
            } else {
                await managers().appChatsManager.deleteChat(-peerId);
            }
            return true;
        },

        leave: async (peerId) => {
            await managers().appChatsManager.leave(-peerId);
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

    // ---- Jobs -------------------------------------------------------------------------------
    // A DevTools call is limited to 30 s, while an upload can take minutes: PHP starts a job,
    // then long-polls it in short calls, so its own timeout applies.
    const api = globalThis.PamTelegram;
    const jobs = new Map();
    let jobSequence = 0;
    api.startJob = (name, args) => {
        if (typeof api[name] !== 'function' || /^(startJob|jobWait|jobCancel)$/.test(name)) {
            throw new Error(`Unknown bridge function ${name}.`);
        }
        const id = ++jobSequence;
        const job = { done: false };
        job.promise = (async () => api[name](...(args || [])))().then(
            (value) => Object.assign(job, { done: true, value }),
            (error) => Object.assign(job, { done: true, error: errorText(error) }),
        );
        jobs.set(id, job);
        return id;
    };
    api.jobWait = async (id, waitMs) => {
        const job = jobs.get(id);
        if (!job) {
            throw new Error('The job is gone (page reloaded?).');
        }
        if (!job.done) {
            await Promise.race([job.promise, new Promise((resolve) => setTimeout(resolve, waitMs))]);
        }
        if (!job.done) {
            return { done: false };
        }
        jobs.delete(id);
        if (job.error !== undefined) {
            throw new Error(job.error);
        }
        return { done: true, value: job.value === undefined ? null : job.value };
    };
    api.jobCancel = (id) => jobs.delete(id);

    rootScope.addEventListener('user_auth', () => setTimeout(ready, 0));
    emit('installed', {});
    if (myId() > 0) {
        ready();
    } else {
        startQr();
    }
})();
