'use strict';
/**
 * Jembatan Bot WhatsApp MikhPay (Baileys).
 *
 * PERINGATAN RAWAN BANNED: program ini memakai jalur TIDAK RESMI
 * (meniru WhatsApp Web). Nomor WhatsApp yang dipakai bisa dibanned
 * permanen oleh WhatsApp. Gunakan nomor khusus bot, bukan nomor
 * utama/pribadi. Risiko sepenuhnya ditanggung pengguna; MikhPay
 * tidak bertanggung jawab atas banned.
 *
 * Konfigurasi lewat environment:
 *   MIKHPAY_URL           URL publik MikhPay, mis. https://contoh.com
 *   MIKHPAY_BRIDGE_TOKEN  token jembatan dari menu admin Aplikasi WhatsApp
 *   MIKHPAY_WA_AUTH_DIR   folder sesi WhatsApp (default ./auth-state)
 *
 * Perilaku anti-banned: hanya membalas chat masuk (tidak broadcast),
 * jeda balasan acak 2-6 detik, batas laju per nomor, abaikan grup,
 * status, dan pesan dari diri sendiri.
 */
const path = require('path');

const BASE = (process.env.MIKHPAY_URL || '').replace(/\/+$/, '');
const TOKEN = process.env.MIKHPAY_BRIDGE_TOKEN || '';
const AUTH_DIR = process.env.MIKHPAY_WA_AUTH_DIR
  || path.join(__dirname, 'auth-state');
if (!BASE || !TOKEN) {
  console.error('MIKHPAY_URL dan MIKHPAY_BRIDGE_TOKEN wajib diisi. '
    + 'Token dibuat dari menu admin MikhPay > Aplikasi WhatsApp.');
  process.exit(1);
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const humanDelay = () => sleep(2000 + Math.floor(Math.random() * 4000));

async function post(action, payload) {
  const res = await fetch(BASE + '/whatsapp_webhook.php', {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'X-MikhPay-Bridge-Token': TOKEN,
    },
    body: JSON.stringify(Object.assign({ action }, payload || {})),
  });
  const data = await res.json().catch(() => null);
  if (!res.ok || !data) {
    throw new Error('MikhPay menjawab HTTP ' + res.status);
  }
  return data;
}

async function reportStatus(state, extra) {
  try {
    await post('status', Object.assign({ state }, extra || {}));
  } catch (e) {
    console.error('Gagal lapor status ke MikhPay:', e.message);
  }
}

const lastReplyAt = new Map();
function rateAllow(number) {
  const now = Date.now();
  const hits = (lastReplyAt.get(number) || []).filter((t) => now - t < 600000);
  if (hits.length >= 20) return false;
  hits.push(now);
  lastReplyAt.set(number, hits);
  return true;
}

async function main() {
  const {
    default: makeWASocket,
    useMultiFileAuthState,
    DisconnectReason,
    fetchLatestBaileysVersion,
  } = require('@whiskeysockets/baileys');
  const pino = require('pino');
  const { state, saveCreds } = await useMultiFileAuthState(AUTH_DIR);
  const { version } = await fetchLatestBaileysVersion().catch(() => ({}));
  const sock = makeWASocket({
    version,
    auth: state,
    logger: pino({ level: 'silent' }),
    markOnlineOnConnect: false,
  });
  sock.ev.on('creds.update', saveCreds);

  sock.ev.on('connection.update', async (update) => {
    const { connection, lastDisconnect, qr } = update;
    if (qr) {
      console.log('QR pairing diterima; scan dari menu admin Aplikasi WhatsApp.');
      await reportStatus('qr', { qr });
    }
    if (connection === 'open') {
      const number = (sock.user && sock.user.id || '').split(':')[0].split('@')[0];
      console.log('Terhubung sebagai', number);
      await reportStatus('connected', { number });
    }
    if (connection === 'close') {
      const code = lastDisconnect && lastDisconnect.error
        && lastDisconnect.error.output
        && lastDisconnect.error.output.statusCode;
      await reportStatus('offline', {});
      if (code === DisconnectReason.loggedOut) {
        console.error('Sesi WhatsApp keluar/dibanned. Hapus folder auth-state '
          + 'dan pairing ulang dengan nomor khusus bot yang lain bila perlu.');
        process.exit(1);
      }
      console.log('Koneksi putus, menyambung ulang dalam 5 detik…');
      setTimeout(() => main().catch(fatal), 5000);
    }
  });

  // Hanya membalas chat masuk pribadi; grup/status/diri sendiri diabaikan.
  sock.ev.on('messages.upsert', async ({ messages, type }) => {
    if (type !== 'notify') return;
    for (const msg of messages) {
      try {
        const jid = msg.key && msg.key.remoteJid || '';
        if (!jid.endsWith('@s.whatsapp.net')) continue;
        if (msg.key.fromMe) continue;
        const number = jid.split('@')[0];
        const text = (msg.message && (msg.message.conversation
          || (msg.message.extendedTextMessage
            && msg.message.extendedTextMessage.text))) || '';
        if (!text.trim() || !rateAllow(number)) continue;
        const data = await post('incoming', { number, text: text.slice(0, 500) });
        const reply = data && data.reply;
        if (!reply || !reply.text) continue;
        await humanDelay();
        if (reply.image_base64) {
          await sock.sendMessage(jid, {
            image: Buffer.from(reply.image_base64, 'base64'),
            caption: reply.text,
          });
        } else {
          await sock.sendMessage(jid, { text: reply.text });
        }
      } catch (e) {
        console.error('Gagal memproses pesan masuk:', e.message);
      }
    }
  });

  // Pairing pakai nomor HP: admin meminta kode 8 digit dari menu
  // Aplikasi WhatsApp; permintaan datang lewat polling outbox, kode
  // dilaporkan balik hanya ke server (tampil di admin, tidak di log).
  const pairingHandled = new Set();
  async function handlePairingRequest(req) {
    if (!req || !req.id || !req.number || pairingHandled.has(req.id)) return;
    pairingHandled.add(req.id);
    try {
      if (state.creds && state.creds.registered) {
        throw new Error('Sesi WhatsApp sudah terdaftar/terhubung. '
          + 'Hapus folder auth-state di server bila ingin pairing nomor lain.');
      }
      const code = await sock.requestPairingCode(String(req.number));
      await post('pairing_code', { id: req.id, code: String(code || '') });
      console.log('Kode pairing nomor HP dibuat; lihat di menu admin Aplikasi WhatsApp.');
    } catch (e) {
      console.error('Gagal meminta kode pairing:', e.message);
      await post('pairing_code', {
        id: req.id,
        error: 'Jembatan gagal meminta kode pairing (' + e.message
          + '). Pastikan jembatan berjalan, nomor benar, lalu minta ulang atau pakai QR.',
      }).catch(() => {});
    }
  }

  // Antrean keluar (kode voucher/status) dari MikhPay.
  for (;;) {
    try {
      const data = await post('outbox', {});
      await handlePairingRequest(data && data.pairing_request);
      const messages = (data && data.messages) || [];
      const acked = [];
      for (const item of messages) {
        await humanDelay();
        await sock.sendMessage(item.number + '@s.whatsapp.net',
          { text: item.text });
        acked.push(item.id);
      }
      if (acked.length) await post('ack', { ids: acked });
    } catch (e) {
      console.error('Gagal mengambil antrean keluar:', e.message);
      await sleep(10000);
    }
    await sleep(5000);
  }
}

function fatal(e) {
  console.error('Jembatan WhatsApp berhenti:', e && e.message || e);
  process.exit(1);
}
main().catch(fatal);
