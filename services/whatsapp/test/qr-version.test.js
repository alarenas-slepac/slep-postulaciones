import test from 'node:test';
import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import { Session } from '../src/session.js';

const version = [2, 3000, 1000000001];

function setup(t, fetchWebVersion) {
    const versions = [];
    const pending = new Set();
    const meta = new Map();
    const session = new Session({
        store: { meta: key => meta.get(key), setMeta: (key, value) => meta.set(key, value) },
        authFactory: () => ({ state: { creds: {} } }),
        reasons: { loggedOut: 401, forbidden: 403 },
        logger: () => {},
        qrImage: async () => 'data:image/png;base64,AA==',
        fetchWebVersion,
        createSocket: (_auth, selected) => {
            versions.push(selected);
            return { ev: new EventEmitter(), end: async () => {} };
        },
        schedule: fn => { pending.add(fn); return fn; },
        cancel: fn => pending.delete(fn),
    });
    t.after(() => session.close());
    async function disconnect(statusCode) {
        session.socket.ev.emit('connection.update', {
            connection: 'close', lastDisconnect: { error: { output: { statusCode } } },
        });
        await session.tail;
        for (const fn of [...pending]) {
            pending.delete(fn);
            fn();
            await session.tail;
        }
    }
    return { session, versions, disconnect };
}

test('un 405 actualiza la versión para el QR y la conserva al reiniciar el socket tras vincular', async t => {
    let calls = 0;
    const { session, versions, disconnect } = setup(t, async () => {
        calls++;
        return { isLatest: true, version };
    });
    await session.renewQr();
    assert.equal(calls, 0);
    await disconnect(405);
    assert.deepEqual(versions, [undefined, version]);
    session.socket.ev.emit('connection.update', { qr: 'prueba' });
    await session.tail;
    assert.equal(session.status().state, 'qr');
    await disconnect(515);
    assert.equal(calls, 1);
    assert.deepEqual(versions.at(-1), version);
    assert.throws(() => session.getQr(), { code: 'qr_expired' });
    await disconnect(403);
    assert.equal(session.status().state, 'paused');
    assert.equal(calls, 1);
});

test('fallos de consulta y versiones inválidas conservan la versión anterior y el límite de reintentos', async t => {
    let calls = 0;
    const { session, versions, disconnect } = setup(t, async () => {
        calls++;
        if (calls === 1) return { isLatest: true, version };
        if (calls === 2) throw new Error('timeout');
        if (calls === 3) return { isLatest: false, version: [2, 3000, 123] };
        return { isLatest: true, version: [2, 3000, -1] };
    });
    await session.renewQr();
    for (let i = 0; i < 7; i++) await disconnect(405);
    assert.equal(session.status().state, 'paused');
    assert.equal(calls, 6);
    assert.deepEqual(versions, [undefined, ...Array(6).fill(version)]);
});
