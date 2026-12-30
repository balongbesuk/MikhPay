/**
 * Jembatan Bot WhatsApp MikhPay (Baileys v7, ESM, Node >= 20).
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
 *   MIKHPAY_WA_AUTH_DIR   folder sesi WhatsApp (default ./auth-state);
 *                         sesi disimpan SQLite (auth.db di folder itu,
 *                         butuh Node >= 22.5 untuk node:sqlite; Node
 *                         lebih lama otomatis fallback multi-file).
 *                         Sesi multi-file lama dimigrasi otomatis ke
 *                         SQLite tanpa pairing ulang, berkas lama
 *                         dipertahankan sebagai cadangan.
 *
 * Perilaku anti-banned: hanya membalas chat masuk (tidak broadcast),
 * jeda balasan acak 2-6 detik, batas laju per nomor, abaikan grup,
 * status, dan pesan dari diri sendiri.
 *
 * Siklus hidup: SATU socket aktif dan SATU loop polling untuk seluruh
 * proses. Reconnect mengganti socket aktif (generasi baru); socket lama
 * tidak lagi menerima pairing/outbox/pesan. Ini mencegah
 * requestPairingCode dipanggil di socket yang sudah tertutup
 * ("Connection Closed") oleh loop polling lama.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import makeWASocket, {
  DisconnectReason,
  fetchLatestBaileysVersion,
  getInteractiveResponse,
  migrateAuthState,
  useMultiFileAuthState,
  useSqliteAuthState,
} from '@whiskeysockets/baileys';
import pino from 'pino';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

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
const seenMessageIds = new Set();
function rateAllow(number) {
  const now = Date.now();
  const hits = (lastReplyAt.get(number) || []).filter((t) => now - t < 600000);
  if (hits.length >= 20) return false;
  hits.push(now);
  lastReplyAt.set(number, hits);
  return true;
}

/** Samarkan nomor untuk log: cukup awalan + 2 digit terakhir. */
function maskNumber(number) {
  const s = String(number || '');
  if (s.length <= 6) return s ? '***' : '(tanpa nomor)';
  return s.slice(0, 4) + '***' + s.slice(-2);
}

// WhatsApp kini mengirim banyak chat pribadi dengan jid @lid (LID,
// identitas samaran), bukan nomor@s.whatsapp.net. Nomor asli ada di
// remoteJidAlt/senderPn. Balasan harus dikirim ke jid asal pesan
// (@lid) agar sampai; pemetaan nomor->jid LID disimpan agar antrean
// keluar (kode voucher) juga memakai jid yang benar.
const LID_MAP_FILE = path.join(AUTH_DIR, 'lid-map.json');
const lidByNumber = new Map();
try {
  const saved = JSON.parse(fs.readFileSync(LID_MAP_FILE, 'utf8'));
  for (const [num, jid] of Object.entries(saved || {})) {
    if (/^\d+$/.test(num) && String(jid).endsWith('@lid')) {
      lidByNumber.set(num, String(jid));
    }
  }
} catch (e) { /* belum ada pemetaan tersimpan */ }

function rememberLid(number, jid) {
  if (!/^\d+$/.test(String(number || '')) || !String(jid).endsWith('@lid')) return;
  if (lidByNumber.get(number) === jid) return;
  lidByNumber.set(number, jid);
  try {
    fs.mkdirSync(AUTH_DIR, { recursive: true });
    fs.writeFileSync(LID_MAP_FILE,
      JSON.stringify(Object.fromEntries(lidByNumber)), { mode: 0o600 });
  } catch (e) {
    console.error('Gagal menyimpan pemetaan LID:', e.message);
  }
}

/** Ambil teks dari pesan, membuka pembungkus ephemeral/viewOnce/dll. */
function extractText(message) {
  let m = message || {};
  for (let depth = 0; depth < 4; depth++) {
    const inner = m.ephemeralMessage && m.ephemeralMessage.message
      || m.viewOnceMessage && m.viewOnceMessage.message
      || m.viewOnceMessageV2 && m.viewOnceMessageV2.message
      || m.viewOnceMessageV2Extension && m.viewOnceMessageV2Extension.message
      || m.documentWithCaptionMessage && m.documentWithCaptionMessage.message
      || m.editedMessage && m.editedMessage.message;
    if (!inner) break;
    m = inner;
  }
  return m.conversation
    || (m.extendedTextMessage && m.extendedTextMessage.text)
    || (m.imageMessage && m.imageMessage.caption)
    || (m.videoMessage && m.videoMessage.caption)
    || (m.buttonsResponseMessage && m.buttonsResponseMessage.selectedDisplayText)
    || (m.listResponseMessage && m.listResponseMessage.title)
    || '';
}


/**
 * Susun konten Baileys dari balasan/antrean PHP. Semua fitur kaya
 * (tombol, list, kartu salin) degradasi ke teks biasa di sendRich
 * bila WhatsApp menolaknya; teks selalu memuat info yang sama.
 * Mengembalikan daftar konten yang dikirim berurutan.
 */
function buildContents(item) {
  const text = String((item && item.text) || '');
  const contents = [];
  const buttons = Array.isArray(item && item.buttons)
    ? item.buttons.filter((b) => b && b.id && b.text).slice(0, 10) : [];
  const rows = item && item.list && Array.isArray(item.list.rows)
    ? item.list.rows.filter((r) => r && r.id && r.title).slice(0, 10) : [];
  if (buttons.length) {
    // Satu pesan interaktif: gambar (mis. QRIS) menjadi header,
    // body memuat teks pesanan lengkap plus buttons_body (batas
    // bayar tertulis), tombol quick-reply di bawahnya. Tanpa
    // gambar tombol menempel pada teks utama. Bila pesan ber-header
    // ditolak WhatsApp, sendRich fallback ke dua pesan lama
    // (gambar+caption lalu tombol).
    const interactive = {
      body: item.image_base64 && item.buttons_body
        ? text + '\n\n' + String(item.buttons_body) : text,
      nativeFlow: {
        buttons: buttons.map((b) => ({
          type: 'quick_reply',
          id: String(b.id),
          text: String(b.text).slice(0, 20),
        })),
      },
    };
    if (item.image_base64) {
      interactive.header = {
        image: Buffer.from(item.image_base64, 'base64'),
      };
    }
    contents.push({ interactive });
    return contents;
  }
  if (item && item.image_base64) {
    contents.push({
      image: Buffer.from(item.image_base64, 'base64'),
      caption: text,
    });
  }
  if (!item.image_base64 && rows.length) {
    contents.push({
      list: {
        body: text,
        buttonText: String(item.list.button_text || 'Pilih paket'),
        sections: [{
          title: 'Paket',
          rows: rows.map((r) => ({
            id: String(r.id),
            title: String(r.title),
            description: String(r.description || ''),
          })),
        }],
      },
    });
    return contents;
  }
  if (item && item.copy_code) {
    // Kartu salin satu ketuk (offer button) untuk kode voucher:
    // ketuk kartu menyalin kodenya.
    const offer = {
      text: String(item.copy_title || item.copy_code),
      copyCode: String(item.copy_code),
    };
    if (item.copy_expires_at) {
      offer.expirationTime = Number(item.copy_expires_at) * 1000;
    }
    contents.push({
      interactive: {
        body: text,
        nativeFlow: {
          buttons: [{
            type: 'cta_copy',
            text: 'Salin kode',
            code: String(item.copy_code),
          }],
          limitedTimeOffer: offer,
        },
      },
    });
    return contents;
  }
  if (!contents.length) contents.push({ text });
  return contents;
}

function isRichContent(content) {
  return Boolean(content && (content.interactive || content.list));
}

/**
 * Kirim konten berurutan; konten kaya yang ditolak WhatsApp diganti
 * teks biasa (sekali, hanya bila teksnya belum terkirim sebagai
 * caption/pesan). Mengembalikan kunci pesan terakhir terkirim.
 */
async function sendRich(sock, jid, item) {
  const contents = buildContents(item);
  let lastKey = null;
  let textSent = false;
  for (const content of contents) {
    try {
      const sent = await sock.sendMessage(jid, content);
      if (sent && sent.key) lastKey = sent.key;
      if (content.text || content.caption
        || (content.interactive && content.interactive.body === item.text)
        || (content.list && content.list.body === item.text)) {
        textSent = true;
      }
    } catch (e) {
      console.error('Kirim pesan kaya gagal, fallback teks:', e.message);
      if (content.interactive && content.interactive.header
        && content.interactive.header.image && !textSent) {
        // Pesan satu-gelembung ber-header gambar ditolak: fallback
        // dua pesan lama, gambar+caption lalu tombol terpisah.
        const img = await sock.sendMessage(jid, {
          image: content.interactive.header.image,
          caption: item.text,
        });
        if (img && img.key) lastKey = img.key;
        textSent = true;
        try {
          const btn = await sock.sendMessage(jid, {
            interactive: {
              body: String(item.buttons_body || 'Pilih tindakan:'),
              nativeFlow: content.interactive.nativeFlow,
            },
          });
          if (btn && btn.key) lastKey = btn.key;
        } catch (e2) {
          console.error('Kirim tombol fallback gagal:', e2.message);
        }
      } else if (isRichContent(content) && !textSent && item.text) {
        const sent = await sock.sendMessage(jid, { text: item.text });
        if (sent && sent.key) lastKey = sent.key;
        textSent = true;
      } else if (!isRichContent(content)) {
        throw e;
      }
    }
  }
  return lastKey;
}

/** Teks masuk: klik tombol/list menjadi id-nya ('paket:<nama>', 'status', 'batal', 'menu', 'voucher saya', 'bantuan'). */
function extractIncomingText(msg) {
  try {
    const resp = getInteractiveResponse(msg);
    const id = resp && resp.id ? String(resp.id) : '';
    if (id.startsWith('paket:') || id === 'status' || id === 'batal'
        || id === 'menu' || id === 'voucher saya' || id === 'bantuan') {
      return id;
    }
  } catch (e) { /* bukan respons interaktif */ }
  return extractText(msg && msg.message) || '';
}

/** Kunci pesan bersih untuk reaksi/unschedule (id + remoteJid). */
function cleanMsgKey(key) {
  if (!key || !key.id || !key.remoteJid) return null;
  if (!/^[0-9]+@(s\.whatsapp\.net|lid)$/.test(String(key.remoteJid))) {
    return null;
  }
  return {
    id: String(key.id).replace(/[^a-zA-Z0-9_-]/g, ''),
    remoteJid: String(key.remoteJid),
    fromMe: false,
  };
}

/**
 * Tentukan pengirim chat pribadi dari key pesan Baileys.
 * Mengembalikan { number, replyJid } atau { ignore: alasan }.
 */
function resolveSender(key) {
  const jid = (key && key.remoteJid) || '';
  if (key && key.fromMe) return { ignore: 'pesan sendiri' };
  if (jid.endsWith('@g.us')) return { ignore: 'grup' };
  if (jid === 'status@broadcast' || jid.endsWith('@broadcast')) {
    return { ignore: 'status/broadcast' };
  }
  if (jid.endsWith('@newsletter')) return { ignore: 'newsletter/channel' };
  const alt = (key && (key.remoteJidAlt || key.senderPn)) || '';
  if (jid.endsWith('@s.whatsapp.net')) {
    const number = jid.split('@')[0].split(':')[0];
    if (alt.endsWith('@lid')) rememberLid(number, alt);
    return { number, replyJid: jid };
  }
  if (jid.endsWith('@lid')) {
    if (alt.endsWith('@s.whatsapp.net')) {
      const number = alt.split('@')[0].split(':')[0];
      rememberLid(number, jid);
      return { number, replyJid: jid };
    }
    return { ignore: 'jid @lid tanpa nomor asli (remoteJidAlt/senderPn kosong)' };
  }
  return { ignore: 'jid tidak dikenal: ' + (jid.split('@')[1] || '(kosong)') };
}

// --- Keadaan global: tepat satu socket aktif -------------------------
let generation = 0;       // naik tiap socket baru; handler lama jadi basi
let active = null;        // { gen, sock, state, connState, qrAt, closed }
let reconnectTimer = null;
let connecting = false;

function isActive(ctx) {
  return ctx && active === ctx && !ctx.closed;
}

/** Socket siap diminta kode pairing: aktif, belum registered, QR tampil. */
function pairingReady(ctx) {
  return isActive(ctx)
    && !(ctx.state.creds && ctx.state.creds.registered)
    && ctx.qrAt > 0
    && ctx.connState !== 'close'
    && ctx.connState !== 'open';
}

async function waitPairingReady(timeoutMs) {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    if (active && active.state.creds && active.state.creds.registered) {
      throw new Error('Sesi WhatsApp sudah terdaftar/terhubung. '
        + 'Hapus folder auth-state di server bila ingin pairing nomor lain.');
    }
    if (pairingReady(active)) return active;
    await sleep(500);
  }
  throw new Error('socket WhatsApp belum siap pairing (QR belum tampil)');
}

const pairingHandled = new Set();
async function handlePairingRequest(req) {
  if (!req || !req.id || !req.number || pairingHandled.has(req.id)) return;
  pairingHandled.add(req.id);
  let lastError = null;
  // Retry terbatas: Connection Closed biasanya berarti socket berganti
  // di tengah jalan; tunggu socket aktif berikutnya menampilkan QR.
  for (let attempt = 1; attempt <= 3; attempt++) {
    try {
      const ctx = await waitPairingReady(45000);
      const code = await ctx.sock.requestPairingCode(String(req.number));
      await post('pairing_code', { id: req.id, code: String(code || '') });
      console.log('Kode pairing nomor HP dibuat; lihat di menu admin Aplikasi WhatsApp.');
      return;
    } catch (e) {
      lastError = e;
      if (!/connection closed/i.test(e.message || '')) break;
      console.error('Kode pairing gagal (Connection Closed), '
        + 'menunggu socket baru, percobaan ' + attempt + '/3…');
      await sleep(3000);
    }
  }
  console.error('Gagal meminta kode pairing:', lastError && lastError.message);
  await post('pairing_code', {
    id: req.id,
    error: 'Jembatan gagal meminta kode pairing ('
      + (lastError && lastError.message || 'tidak diketahui')
      + '). Pastikan jembatan berjalan, nomor benar, lalu minta ulang atau pakai QR.',
  }).catch(() => {});
}

async function clearAuthState() {
  // Sesi loggedOut tidak bisa dipakai lagi. Hapus hanya folder sesi
  // jembatan ini, lalu sesi pairing baru dimulai bersih.
  const resolved = path.resolve(AUTH_DIR);
  if (resolved === path.parse(resolved).root) {
    throw new Error('MIKHPAY_WA_AUTH_DIR tidak aman untuk dibersihkan');
  }
  await fs.promises.rm(resolved, { recursive: true, force: true });
  await fs.promises.mkdir(resolved, { recursive: true });
  lidByNumber.clear(); // pemetaan LID sesi lama ikut dibersihkan
}


let authClose = null;

/**
 * Muat sesi: SQLite (auth.db) sebagai utama. Bila SQLite masih kosong
 * tetapi sesi multi-file lama ada (creds.json), sesi lama dimigrasi
 * otomatis (migrateAuthState + saveCreds) tanpa pairing ulang dan
 * berkas lama dipertahankan sebagai cadangan. Bila driver SQLite
 * tidak tersedia (Node < 22.5 tanpa better-sqlite3), fallback ke
 * multi-file seperti sebelumnya.
 */
async function loadAuthState() {
  if (authClose) {
    try { authClose(); } catch (e) { /* abaikan */ }
    authClose = null;
  }
  fs.mkdirSync(AUTH_DIR, { recursive: true });
  const dbPath = path.join(AUTH_DIR, 'auth.db');
  try {
    const sqlite = await useSqliteAuthState({ dbPath });
    authClose = sqlite.close;
    const hasCreds = Boolean(sqlite.state.creds
      && (sqlite.state.creds.registered || sqlite.state.creds.me));
    const legacyCreds = path.join(AUTH_DIR, 'creds.json');
    if (!hasCreds && fs.existsSync(legacyCreds)) {
      console.log('Memigrasi sesi lama (multi-file) ke SQLite…');
      const legacy = await useMultiFileAuthState(AUTH_DIR);
      const result = await migrateAuthState({
        from: legacy.state, to: sqlite.state,
      });
      await sqlite.saveCreds();
      console.log('Migrasi sesi ke SQLite selesai (terverifikasi: '
        + (result.verified ? 'ya' : 'tidak') + '); berkas sesi lama '
        + 'dipertahankan sebagai cadangan.');
    }
    return { state: sqlite.state, saveCreds: sqlite.saveCreds };
  } catch (e) {
    console.error('Auth state SQLite tidak tersedia (' + e.message
      + '), memakai multi-file. Node >= 22.5 dianjurkan.');
    authClose = null;
    return useMultiFileAuthState(AUTH_DIR);
  }
}

async function connect() {
  if (connecting) return;
  connecting = true;
  try {
    const { state, saveCreds } = await loadAuthState();
    const { version } = await fetchLatestBaileysVersion().catch(() => ({}));
    const sock = makeWASocket({
      version,
      auth: state,
      logger: pino({ level: 'silent' }),
      markOnlineOnConnect: false,
    });
    const ctx = {
      gen: ++generation, sock, state,
      connState: 'connecting', qrAt: 0, closed: false,
    };
    active = ctx;

    sock.ev.on('creds.update', () => {
      if (isActive(ctx)) saveCreds();
    });

    sock.ev.on('connection.update', async (update) => {
      if (!isActive(ctx)) return; // socket lama: abaikan sepenuhnya
      const { connection, lastDisconnect, qr } = update;
      if (connection) ctx.connState = connection;
      if (qr) {
        ctx.qrAt = Date.now();
        console.log('QR pairing diterima; scan dari menu admin Aplikasi WhatsApp.');
        await reportStatus('qr', { qr });
      }
      if (connection === 'open') {
        const number = (sock.user && sock.user.id || '').split(':')[0].split('@')[0];
        console.log('Terhubung sebagai', number);
        await reportStatus('connected', { number });
      }
      if (connection === 'close') {
        ctx.closed = true;
        if (active === ctx) active = null;
        const code = lastDisconnect && lastDisconnect.error
          && lastDisconnect.error.output
          && lastDisconnect.error.output.statusCode;
        console.log('Koneksi putus, kode alasan: ' + (code || 'tidak ada'));
        await reportStatus('offline', Object.assign(
          code === DisconnectReason.loggedOut ? { reason: 'logged_out' } : {},
          code ? { reason_code: code } : {}));
        if (code === DisconnectReason.loggedOut) {
          console.error('Sesi WhatsApp keluar/dibanned (loggedOut). '
            + 'Membersihkan auth-state dan memulai sesi pairing baru; '
            + 'scan QR / minta kode lagi dari menu admin Aplikasi WhatsApp '
            + 'dengan nomor khusus bot.');
          try { await clearAuthState(); } catch (e) {
            console.error('Gagal membersihkan auth-state:', e.message);
          }
        } else {
          console.log('Koneksi putus, menyambung ulang dalam 5 detik…');
        }
        scheduleReconnect();
      }
    });

    // Hanya membalas chat masuk pribadi (@s.whatsapp.net dan @lid);
    // grup/status/broadcast/diri sendiri diabaikan dengan log alasan.
    sock.ev.on('messages.upsert', async ({ messages, type }) => {
      if (!isActive(ctx)) return;
      // 'append' = pesan tertunda/riwayat sesudah putus. Yang masih
      // baru (<5 menit) tetap dibalas agar pelanggan yang chat saat
      // jembatan putus tidak terabaikan; yang lama diabaikan.
      if (type !== 'notify' && type !== 'append') {
        console.log('Pesan diabaikan: tipe upsert ' + type
          + ' (' + messages.length + ' pesan)');
        return;
      }
      for (const msg of messages) {
        if (type === 'append') {
          const ts = Number(msg.messageTimestamp || 0);
          if (!ts || Date.now() / 1000 - ts > 300) continue;
          const mid = msg.key && msg.key.id;
          if (mid && seenMessageIds.has(mid)) continue;
          if (mid) {
            seenMessageIds.add(mid);
            if (seenMessageIds.size > 500) {
              seenMessageIds.delete(seenMessageIds.values().next().value);
            }
          }
          console.log('Pesan tertunda (<5 menit) diproses sesudah putus.');
        } else if (msg.key && msg.key.id) {
          seenMessageIds.add(msg.key.id);
          if (seenMessageIds.size > 500) {
            seenMessageIds.delete(seenMessageIds.values().next().value);
          }
        }
        try {
          const sender = resolveSender(msg.key || {});
          if (sender.ignore) {
            console.log('Pesan diabaikan: ' + sender.ignore);
            continue;
          }
          const text = extractIncomingText(msg) || '';
          if (!text.trim()) {
            console.log('Pesan diabaikan: tanpa teks dari '
              + maskNumber(sender.number));
            continue;
          }
          console.log('Pesan masuk dari ' + maskNumber(sender.number)
            + ' (' + text.trim().length + ' karakter'
            + (sender.replyJid.endsWith('@lid') ? ', via @lid' : '') + ')');
          if (!rateAllow(sender.number)) {
            console.log('Pesan diabaikan: batas laju '
              + maskNumber(sender.number));
            continue;
          }
          // Centang biru: tandai pesan pelanggan terbaca (gagal
          // diam-diam bila privasi pelanggan mematikannya).
          if (msg.key) {
            sock.readMessages([msg.key]).catch(() => {});
          }
          const data = await post('incoming', {
            number: sender.number,
            text: text.slice(0, 500),
            message_key: cleanMsgKey(msg.key),
          });
          const reply = data && data.reply;
          if (!reply || !reply.text || !isActive(ctx)) continue;
          // Indikator "sedang mengetik" selama jeda manusiawi.
          sock.sendPresenceUpdate('composing', sender.replyJid)
            .catch(() => {});
          await humanDelay();
          if (!isActive(ctx)) continue;
          try {
            await sendRich(sock, sender.replyJid, reply);
          } finally {
            sock.sendPresenceUpdate('paused', sender.replyJid)
              .catch(() => {});
          }
        } catch (e) {
          console.error('Gagal memproses pesan masuk:', e.message);
        }
      }
    });
  } finally {
    connecting = false;
  }
}

function scheduleReconnect() {
  if (reconnectTimer) return; // satu jadwal saja, tidak menumpuk
  reconnectTimer = setTimeout(() => {
    reconnectTimer = null;
    connect().catch((e) => {
      console.error('Gagal menyambung ulang:', e.message);
      scheduleReconnect();
    });
  }, 5000);
}

/**
 * Satu-satunya loop polling proses ini. Pairing request (take-once di
 * server) dan outbox selalu ditangani socket aktif saat itu juga;
 * tidak ada loop lama yang bisa mencuri permintaan untuk socket mati.
 */
async function pollLoop() {
  for (;;) {
    try {
      const data = await post('outbox', {});
      await handlePairingRequest(data && data.pairing_request);
      const messages = (data && data.messages) || [];
      if (messages.length) {
        const ctx = active;
        if (!ctx || ctx.closed || ctx.connState !== 'open') {
          // Belum terhubung: jangan ack, antrean diambil lagi nanti.
          await sleep(5000);
          continue;
        }
        const acked = [];
        const scheduledAcks = [];
        for (const item of messages) {
          if (!isActive(ctx)) break;
          // Pakai jid @lid tersimpan bila nomor itu pernah chat masuk
          // lewat LID; selain itu nomor@s.whatsapp.net seperti biasa.
          const outNumber = String(item.number || '').replace(/\D/g, '');
          const outJid = lidByNumber.get(outNumber)
            || outNumber + '@s.whatsapp.net';
          if (item.type === 'unschedule') {
            // Batalkan pengingat terjadwal (pelanggan membalas STOP).
            const key = cleanMsgKey(item.msg_key);
            if (key) {
              await ctx.sock.unscheduleMessage(outJid, key)
                .catch((e) => console.error(
                  'Gagal membatalkan pesan terjadwal:', e.message));
            }
            acked.push(item.id);
            continue;
          }
          ctx.sock.sendPresenceUpdate('composing', outJid).catch(() => {});
          await humanDelay();
          if (!isActive(ctx)) break;
          try {
            const scheduledAt = Number(item.scheduled_at || 0);
            if (scheduledAt > Math.floor(Date.now() / 1000) + 30) {
              // Pesan terjadwal WhatsApp: terkirim sekarang dalam
              // keadaan terenkripsi, server WhatsApp mempostingnya
              // pada waktunya walau jembatan mati saat itu.
              try {
                const sent = await ctx.sock.sendMessage(
                  outJid, buildContents(item)[0] || { text: item.text },
                  { scheduledTimestamp: scheduledAt });
                if (sent && sent.key && item.order_id) {
                  scheduledAcks.push({
                    id: item.id, order_id: item.order_id,
                    key: cleanMsgKey(sent.key),
                  });
                }
              } catch (e) {
                console.error('Penjadwalan pesan ditolak WhatsApp ('
                  + e.message + '), dikirim langsung sebagai fallback.');
                await sendRich(ctx.sock, outJid, item);
              }
            } else {
              await sendRich(ctx.sock, outJid, item);
            }
            // Reaksi ✅ pada pesan pemesanan pelanggan (mis. voucher
            // terkirim sesudah pembayaran terverifikasi).
            const reactKey = cleanMsgKey(item.react_key);
            if (reactKey) {
              await ctx.sock.sendMessage(outJid, {
                react: { text: '✅', key: reactKey },
              }).catch((e) => console.error(
                'Reaksi gagal (diabaikan):', e.message));
            }
          } finally {
            ctx.sock.sendPresenceUpdate('paused', outJid).catch(() => {});
          }
          acked.push(item.id);
        }
        if (acked.length) {
          await post('ack', { ids: acked, scheduled: scheduledAcks });
        }
      }
    } catch (e) {
      console.error('Gagal mengambil antrean keluar:', e.message);
      await sleep(10000);
    }
    await sleep(5000);
  }
}

async function main() {
  await connect();
  await pollLoop();
}

function fatal(e) {
  console.error('Jembatan WhatsApp berhenti:', e && e.message || e);
  process.exit(1);
}
const isMain = process.argv[1]
  && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url);
if (isMain) main().catch(fatal);

export {
  buildContents, cleanMsgKey, extractIncomingText, extractText,
  isRichContent, loadAuthState, maskNumber, rateAllow, resolveSender,
  sendRich,
};
