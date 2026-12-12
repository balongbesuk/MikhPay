package com.mikhpay.forwarder

import android.content.Context
import android.util.Log
import okhttp3.*
import okhttp3.MediaType.Companion.toMediaTypeOrNull
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONArray
import org.json.JSONObject
import java.io.IOException

/**
 * Antrean webhook persisten (H-03): notifikasi pembayaran yang gagal terkirim
 * (jaringan putus / server 5xx / HP offline) disimpan di SharedPreferences
 * dan dikirim ulang otomatis dengan backoff, maks. 24 jam sejak pertama
 * masuk antrean. `event_id` yang SAMA dipakai di tiap percobaan ulang,
 * sehingga dedup server (qris_verify.php / processQrisSettlement) tidak
 * membuat voucher ganda.
 *
 * Sengaja TIDAK memakai WorkManager/Room: keduanya dependensi + toolchain
 * baru yang tidak bisa diverifikasi tanpa build APK di VM ini. Antrean ini
 * hanya memakai SharedPreferences + OkHttp yang sudah ada. Konsekuensinya:
 * pengiriman ulang terjadi saat aplikasi/listener hidup (saat notifikasi
 * baru masuk, saat MainActivity dibuka, atau lewat tombol "Kirim Ulang"),
 * bukan lewat pekerja latar terjadwal — entri tetap tersimpan lintas
 * restart HP dan dicoba lagi begitu aplikasi dibuka.
 *
 * Yang TIDAK masuk antrean (percobaan ulang tidak akan membantu):
 * - HTTP 4xx (server menolak: token salah, payload ditolak) → dicatat ERROR.
 * - Notifikasi yang ditolak filter H-02 / gagal parse nominal.
 *
 * Isi antrean minimal (H-06): hanya url, nominal, pengirim, waktu,
 * event_id, dan hitungan percobaan. Judul/isi notifikasi lengkap TIDAK
 * disimpan — server hanya butuh nominal + event_id + waktu + pengirim.
 */
object WebhookQueue {

    private const val TAG = "MikhPayQueue"
    private const val PREFS_NAME = "MikhPaySettings"
    private const val KEY_QUEUE = "webhook_queue"
    private const val KEY_LOGS = "notification_logs"

    /** Entri lebih tua dari ini dibuang (tidak dicoba lagi). */
    private const val MAX_AGE_MS = 24L * 60 * 60 * 1000

    /** Batas entri agar antrean tidak membengkak; entri tertua dibuang. */
    private const val MAX_ENTRIES = 50

    /** Backoff antar percobaan: 30 dtk, 2 mnt, 10 mnt, 30 mnt, 1 jam, 3 jam, 6 jam. */
    private val BACKOFF_MS = longArrayOf(
        30_000L, 120_000L, 600_000L, 1_800_000L, 3_600_000L, 10_800_000L, 21_600_000L
    )

    private val client = OkHttpClient()

    data class Entry(
        val url: String,
        val amount: String,
        val sender: String,
        val timestamp: Long,
        val eventId: String,
        val attempts: Int,
        val nextRetryAt: Long,
        val enqueuedAt: Long
    )

    /** Masukkan ke antrean (dedup per event_id); false bila event_id sudah ada. */
    fun enqueue(context: Context, url: String, amount: String, sender: String, timestamp: Long, eventId: String): Boolean {
        val entries = load(context).toMutableList()
        if (entries.any { it.eventId == eventId }) return false
        val now = System.currentTimeMillis()
        entries.add(Entry(url, amount, sender, timestamp, eventId, 0, now + BACKOFF_MS[0], now))
        while (entries.size > MAX_ENTRIES) entries.removeAt(0)
        save(context, entries)
        Log.i(TAG, "Webhook masuk antrean ($sender, Rp $amount) — kirim ulang otomatis maks. 24 jam.")
        return true
    }

    /** Jumlah entri yang masih menunggu di antrean. */
    fun pendingCount(context: Context): Int = load(context).size

    /** Kirim ulang sekarang untuk satu event_id (tombol "Kirim Ulang" di log). */
    fun retryNow(context: Context, eventId: String): Boolean {
        val entries = load(context).toMutableList()
        var found = false
        for (i in entries.indices) {
            if (entries[i].eventId == eventId) {
                entries[i] = entries[i].copy(nextRetryAt = 0L)
                found = true
            }
        }
        if (!found) return false
        save(context, entries)
        flush(context)
        return true
    }

    /** Kirim semua entri yang sudah jatuh tempo. Dipanggil saat aplikasi dibuka, saat notifikasi baru masuk, dan setelah enqueue. */
    fun flush(context: Context) {
        val appContext = context.applicationContext
        val apiKey = SecurePrefs.getApiKey(appContext)
        if (apiKey.isEmpty()) {
            Log.w(TAG, "Antrean tidak dikirim: API Key belum diatur.")
            return
        }
        val now = System.currentTimeMillis()
        val entries = load(appContext).toMutableList()
        // Buang entri kedaluwarsa (> 24 jam) sebelum mencoba.
        val kept = entries.filter { now - it.enqueuedAt <= MAX_AGE_MS }
        if (kept.size != entries.size) {
            Log.i(TAG, "Membuang ${entries.size - kept.size} entri antrean kedaluwarsa (> 24 jam).")
            save(appContext, kept)
            for (expired in entries.filter { now - it.enqueuedAt > MAX_AGE_MS }) {
                appendLog(appContext, "ANTREAN_KEDALUWARSA", expired.sender, expired.amount, "Antrean kedaluwarsa (> 24 jam) — entri dibuang tanpa terkirim.", expired.eventId, null)
            }
        }
        for (entry in kept) {
            if (entry.nextRetryAt > now) continue
            sendOnce(appContext, apiKey, entry)
        }
    }

    private fun sendOnce(context: Context, apiKey: String, entry: Entry) {
        if (!UrlPolicy.isAllowed(entry.url)) {
            // URL tidak lagi diizinkan (mis. diubah ke http publik) — buang entri.
            remove(context, entry.eventId)
            appendLog(context, "URL_DITOLAK", entry.sender, entry.amount, "Ditolak: Webhook URL tidak lagi diizinkan — entri antrean dibuang.", entry.eventId, null)
            return
        }
        val json = JSONObject()
        json.put("amount", entry.amount)
        json.put("sender", entry.sender)
        json.put("timestamp", entry.timestamp)
        json.put("event_id", entry.eventId)
        json.put("api_key", apiKey)
        val body = json.toString().toRequestBody("application/json; charset=utf-8".toMediaTypeOrNull())
        // H-01: API key hanya lewat header X-API-Key + body — TIDAK lewat query string.
        val request = Request.Builder()
            .url(entry.url)
            .addHeader("X-API-Key", apiKey)
            .post(body)
            .build()
        client.newCall(request).enqueue(object : Callback {
            override fun onFailure(call: Call, e: IOException) {
                reschedule(context, entry, "Gagal koneksi")
            }

            override fun onResponse(call: Call, response: Response) {
                // Badan respons tidak disimpan ke logcat (H-06); hanya kode + status.
                val code = response.code
                response.close()
                if (code in 200..299) {
                    remove(context, entry.eventId)
                    appendLog(context, "SUCCESS", entry.sender, entry.amount, "Berhasil terkirim (kirim ulang dari antrean).", entry.eventId, null)
                    Log.i(TAG, "Kirim ulang antrean berhasil (${entry.sender}, Rp ${entry.amount}).")
                } else if (code in 400..499) {
                    // Server menolak — percobaan ulang tidak akan membantu.
                    remove(context, entry.eventId)
                    appendLog(context, "ERROR", entry.sender, entry.amount, "Ditolak server (HTTP $code) — tidak dikirim ulang.", entry.eventId, null)
                } else {
                    reschedule(context, entry, "Server error HTTP $code")
                }
            }
        })
    }

    /** Jadwalkan percobaan berikut dengan backoff; buang bila sudah > 24 jam. */
    private fun reschedule(context: Context, entry: Entry, reason: String) {
        val now = System.currentTimeMillis()
        val entries = load(context).toMutableList()
        val idx = entries.indexOfFirst { it.eventId == entry.eventId }
        if (idx == -1) return
        if (now - entry.enqueuedAt > MAX_AGE_MS) {
            entries.removeAt(idx)
            save(context, entries)
            appendLog(context, "ANTREAN_KEDALUWARSA", entry.sender, entry.amount, "Gagal terkirim setelah 24 jam percobaan ulang — entri dibuang.", entry.eventId, null)
            return
        }
        val attempts = entry.attempts + 1
        val delay = BACKOFF_MS[minOf(attempts - 1, BACKOFF_MS.size - 1)]
        entries[idx] = entry.copy(attempts = attempts, nextRetryAt = now + delay)
        save(context, entries)
        Log.i(TAG, "Kirim ulang antrean gagal ($reason) — percobaan ke-$attempts dalam ${delay / 1000} dtk.")
    }

    private fun remove(context: Context, eventId: String) {
        val entries = load(context).filter { it.eventId != eventId }
        save(context, entries)
    }

    private fun load(context: Context): List<Entry> {
        val prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
        val raw = prefs.getString(KEY_QUEUE, "[]") ?: "[]"
        val out = mutableListOf<Entry>()
        try {
            val arr = JSONArray(raw)
            for (i in 0 until arr.length()) {
                val o = arr.getJSONObject(i)
                out.add(
                    Entry(
                        url = o.optString("url", ""),
                        amount = o.optString("amount", ""),
                        sender = o.optString("sender", ""),
                        timestamp = o.optLong("timestamp", 0L),
                        eventId = o.optString("event_id", ""),
                        attempts = o.optInt("attempts", 0),
                        nextRetryAt = o.optLong("next_retry_at", 0L),
                        enqueuedAt = o.optLong("enqueued_at", 0L)
                    )
                )
            }
        } catch (_: Exception) {
            // Antrean rusak — mulai dari kosong daripada crash.
        }
        return out
    }

    private fun save(context: Context, entries: List<Entry>) {
        val arr = JSONArray()
        for (e in entries) {
            arr.put(
                JSONObject().apply {
                    put("url", e.url)
                    put("amount", e.amount)
                    put("sender", e.sender)
                    put("timestamp", e.timestamp)
                    put("event_id", e.eventId)
                    put("attempts", e.attempts)
                    put("next_retry_at", e.nextRetryAt)
                    put("enqueued_at", e.enqueuedAt)
                }
            )
        }
        context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
            .edit().putString(KEY_QUEUE, arr.toString()).apply()
    }

    /** Menulis baris log dengan format yang sama seperti listener (maks. 20 entri). */
    private fun appendLog(context: Context, status: String, sender: String, amount: String, message: String, eventId: String?, detail: String?) {
        val prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
        val logsStr = prefs.getString(KEY_LOGS, "[]") ?: "[]"
        try {
            val jsonArray = JSONArray(logsStr)
            val log = JSONObject().apply {
                put("timestamp", System.currentTimeMillis())
                put("status", status)
                put("sender", sender)
                put("amount", amount)
                put("message", message)
                if (eventId != null) put("event_id", eventId)
                if (detail != null) put("detail", detail)
            }
            val newArray = JSONArray()
            newArray.put(log)
            for (i in 0 until minOf(jsonArray.length(), 19)) {
                newArray.put(jsonArray.getJSONObject(i))
            }
            prefs.edit().putString(KEY_LOGS, newArray.toString()).apply()
        } catch (_: Exception) {
        }
    }
}
