import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

// Env wajib diisi sebelum index.js diimpor (guard di atas modul).
process.env.MIKHPAY_URL = 'https://contoh.invalid';
process.env.MIKHPAY_BRIDGE_TOKEN = 'token-uji';
process.env.MIKHPAY_WA_AUTH_DIR = fs.mkdtempSync(
  path.join(os.tmpdir(), 'mikhpay-wa-bridge-test-'));

const {
  buildContents, cleanMsgKey, extractIncomingText, extractText,
  loadAuthState, maskNumber, rateAllow, resolveSender, sendRich,
} = await import('../index.js');

test('resolveSender: nomor biasa dan @lid', () => {
  assert.deepEqual(
    resolveSender({ remoteJid: '628123456789@s.whatsapp.net' }),
    { number: '628123456789', replyJid: '628123456789@s.whatsapp.net' });
  assert.deepEqual(
    resolveSender({
      remoteJid: '123456789@lid',
      remoteJidAlt: '628123456789@s.whatsapp.net',
    }),
    { number: '628123456789', replyJid: '123456789@lid' });
  assert.match(resolveSender({ remoteJid: '123456789@lid' }).ignore, /@lid/);
  assert.equal(resolveSender({ remoteJid: '1@g.us' }).ignore, 'grup');
});

test('extractText: conversation, caption, ephemeral', () => {
  assert.equal(extractText({ conversation: 'menu' }), 'menu');
  assert.equal(extractText({ imageMessage: { caption: 'halo' } }), 'halo');
  assert.equal(
    extractText({ ephemeralMessage: { message: { conversation: 'ya' } } }),
    'ya');
  assert.equal(extractText(null), '');
});

test('maskNumber dan rateAllow', () => {
  assert.equal(maskNumber('628123456789'), '6281***89');
  for (let i = 0; i < 20; i++) assert.equal(rateAllow('628999'), true);
  assert.equal(rateAllow('628999'), false);
});

test('buildContents: tombol quick-reply menu paket', () => {
  const [c] = buildContents({
    text: 'Pilih paket',
    buttons: [
      { id: 'paket:2-Jam', text: '2-Jam' },
      { id: 'paket:1-Hari', text: '1-Hari' },
    ],
  });
  assert.equal(c.interactive.body, 'Pilih paket');
  assert.deepEqual(c.interactive.nativeFlow.buttons, [
    { type: 'quick_reply', id: 'paket:2-Jam', text: '2-Jam' },
    { type: 'quick_reply', id: 'paket:1-Hari', text: '1-Hari' },
  ]);
});

test('buildContents: list bila paket banyak', () => {
  const [c] = buildContents({
    text: 'Pilih paket',
    list: {
      button_text: 'Pilih paket',
      rows: [{ id: 'paket:A', title: 'A', description: 'Rp 1.000' }],
    },
  });
  assert.equal(c.list.buttonText, 'Pilih paket');
  assert.equal(c.list.sections[0].rows[0].id, 'paket:A');
});

test('buildContents: voucher teks biasa + tombol Menu, tanpa kartu salin', () => {
  const [c] = buildContents({
    text: 'Kode voucher: ```abcd1234```',
    buttons: [{ id: 'menu', text: 'Menu' }],
  });
  assert.match(c.interactive.body, /abcd1234/);
  assert.deepEqual(c.interactive.nativeFlow.buttons, [
    { type: 'quick_reply', id: 'menu', text: 'Menu' },
  ]);
  assert.equal(c.interactive.nativeFlow.limitedTimeOffer, undefined);
  // copy_code lama diabaikan: tidak ada jalur kartu salin lagi.
  assert.deepEqual(
    buildContents({ text: 'Kode voucher: abcd1234', copy_code: 'abcd1234' }),
    [{ text: 'Kode voucher: abcd1234' }]);
});

test('buildContents: QRIS header + teks + batas bayar + tombol satu pesan', () => {
  const contents = buildContents({
    text: 'Pesanan dibuat\nBayar tepat Rp 5.045',
    image_base64: Buffer.from('png').toString('base64'),
    buttons: [
      { id: 'status', text: 'Cek Status' },
      { id: 'batal', text: 'Batal' },
    ],
    buttons_body: '⏳ Batas bayar sampai pukul 07.37. '
      + 'Sudah bayar atau berubah pikiran?',
  });
  assert.equal(contents.length, 1);
  const c = contents[0].interactive;
  assert.ok(Buffer.isBuffer(c.header.image));
  assert.match(c.body, /Bayar tepat Rp 5\.045/);
  assert.match(c.body, /Batas bayar sampai pukul 07\.37/);
  assert.deepEqual(c.nativeFlow.buttons, [
    { type: 'quick_reply', id: 'status', text: 'Cek Status' },
    { type: 'quick_reply', id: 'batal', text: 'Batal' },
  ]);
  assert.equal(c.nativeFlow.limitedTimeOffer, undefined);
});

test('sendRich: header gambar ditolak -> fallback dua pesan', async () => {
  const sent = [];
  const sock = {
    sendMessage: async (jid, content) => {
      if (content.interactive && content.interactive.header) {
        throw new Error('header ditolak');
      }
      sent.push(content);
      return { key: { id: 'X2', remoteJid: jid } };
    },
  };
  await sendRich(sock, '6281@s.whatsapp.net', {
    text: 'Bayar tepat Rp 5.045',
    image_base64: Buffer.from('png').toString('base64'),
    buttons: [
      { id: 'status', text: 'Cek Status' },
      { id: 'batal', text: 'Batal' },
    ],
    buttons_body: '⏳ Batas bayar sampai pukul 07.37.',
  });
  assert.equal(sent.length, 2);
  assert.ok(sent[0].image);
  assert.equal(sent[0].caption, 'Bayar tepat Rp 5.045');
  assert.match(sent[1].interactive.body, /Batas bayar sampai pukul/);
  assert.equal(sent[1].interactive.nativeFlow.buttons.length, 2);
  assert.equal(sent[1].interactive.nativeFlow.limitedTimeOffer, undefined);
});

test('buildContents: teks biasa tanpa fitur kaya', () => {
  assert.deepEqual(buildContents({ text: 'halo' }), [{ text: 'halo' }]);
});

test('sendRich: konten kaya ditolak -> fallback teks', async () => {
  const sent = [];
  const sock = {
    sendMessage: async (jid, content) => {
      if (content.interactive) throw new Error('ditolak');
      sent.push(content);
      return { key: { id: 'X1', remoteJid: jid } };
    },
  };
  await sendRich(sock, '6281@s.whatsapp.net', {
    text: 'Pilih paket',
    buttons: [{ id: 'paket:A', text: 'A' }],
  });
  assert.deepEqual(sent, [{ text: 'Pilih paket' }]);
});

test('buildContents: tombol cepat Menu jadi quick-reply', () => {
  const [c] = buildContents({
    text: 'Pesanan dibatalkan. Ketuk *Menu* atau ketik *menu*.',
    buttons: [{ id: 'menu', text: 'Menu' }],
  });
  assert.deepEqual(c.interactive.nativeFlow.buttons,
    [{ type: 'quick_reply', id: 'menu', text: 'Menu' }]);
  assert.match(c.interactive.body, /Ketuk \*Menu\*/);
});

test('buildContents: tombol Ingatkan Saya/Menu pada pesan voucher', () => {
  const [c] = buildContents({
    text: 'Kode voucher: ```abcd1234```',
    buttons: [
      { id: 'YA', text: 'Ingatkan Saya' },
      { id: 'menu', text: 'Menu' },
    ],
  });
  assert.deepEqual(c.interactive.nativeFlow.buttons, [
    { type: 'quick_reply', id: 'YA', text: 'Ingatkan Saya' },
    { type: 'quick_reply', id: 'menu', text: 'Menu' },
  ]);
});

test('extractIncomingText: klik tombol menjadi id paket', () => {
  const msg = {
    key: { remoteJid: '6281@s.whatsapp.net', id: 'M1' },
    message: {
      templateButtonReplyMessage: {
        selectedId: 'paket:1-Hari',
        selectedDisplayText: '1-Hari',
      },
    },
  };
  assert.equal(extractIncomingText(msg), 'paket:1-Hari');
  for (const id of ['status', 'batal', 'menu', 'voucher saya', 'bantuan', 'kirim ulang', 'hubungi admin', 'YA', 'STOP']) {
    assert.equal(extractIncomingText({ message: {
      templateButtonReplyMessage: {
        selectedId: id, selectedDisplayText: id } } }), id);
  }
  assert.equal(
    extractIncomingText({ message: { conversation: 'menu' } }), 'menu');
});

test('buildContents: tombol URL Chat Admin jadi cta_url', () => {
  const [c] = buildContents({
    text: 'Chat admin via WhatsApp: https://wa.me/6287777777777',
    buttons: [{ text: 'Chat Admin', url: 'https://wa.me/6287777777777' }],
  });
  assert.deepEqual(c.interactive.nativeFlow.buttons, [
    { type: 'cta_url', text: 'Chat Admin', url: 'https://wa.me/6287777777777' },
  ]);
  assert.match(c.interactive.body, /wa\.me/);
});

test('buildContents: cta_url tidak dicampur quick-reply', () => {
  const [c] = buildContents({
    text: 'Hubungi admin',
    buttons: [
      { id: 'menu', text: 'Menu' },
      { text: 'Chat Admin', url: 'https://wa.me/6287777777777' },
    ],
  });
  assert.deepEqual(c.interactive.nativeFlow.buttons, [
    { type: 'cta_url', text: 'Chat Admin', url: 'https://wa.me/6287777777777' },
  ]);
  // URL bukan https dibuang, jatuh ke teks biasa.
  assert.deepEqual(buildContents({
    text: 'Hubungi admin',
    buttons: [{ text: 'Chat Admin', url: 'javascript:alert(1)' }],
  }), [{ text: 'Hubungi admin' }]);
});

test('cleanMsgKey: hanya id + jid pribadi', () => {
  assert.deepEqual(
    cleanMsgKey({ id: 'ABC-1', remoteJid: '6281@s.whatsapp.net', fromMe: true }),
    { id: 'ABC-1', remoteJid: '6281@s.whatsapp.net', fromMe: false });
  assert.equal(cleanMsgKey({ id: 'A', remoteJid: '1@g.us' }), null);
  assert.equal(cleanMsgKey(null), null);
});

test('auth SQLite: sesi multi-file lama dimigrasi tanpa pairing ulang', async () => {
  const authDir = process.env.MIKHPAY_WA_AUTH_DIR;
  const { useMultiFileAuthState } =
    await import('@whiskeysockets/baileys');
  const legacy = await useMultiFileAuthState(authDir);
  legacy.state.creds.me = { id: '628123456789:1@s.whatsapp.net' };
  legacy.state.creds.registered = true;
  await legacy.saveCreds();
  assert.ok(fs.existsSync(path.join(authDir, 'creds.json')));
  const loaded = await loadAuthState();
  assert.ok(fs.existsSync(path.join(authDir, 'auth.db')));
  assert.equal(loaded.state.creds.me.id, '628123456789:1@s.whatsapp.net');
  // Berkas lama dipertahankan sebagai cadangan.
  assert.ok(fs.existsSync(path.join(authDir, 'creds.json')));
  // Muat ulang: kini dari SQLite, tetap sama.
  const again = await loadAuthState();
  assert.equal(again.state.creds.me.id, '628123456789:1@s.whatsapp.net');
});
