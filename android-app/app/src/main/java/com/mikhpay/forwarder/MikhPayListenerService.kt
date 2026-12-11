package com.mikhpay.forwarder

import android.app.Notification
import android.content.Context
import android.service.notification.NotificationListenerService
import android.service.notification.StatusBarNotification
import android.util.Log
import okhttp3.*
import okhttp3.MediaType.Companion.toMediaTypeOrNull
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONObject
import java.io.IOException
import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit
import java.util.concurrent.TimeoutException

class MikhPayListenerService : NotificationListenerService() {

    private val TAG = "MikhPayForwarder"
    private val client = OkHttpClient()
    private val refreshHandler = android.os.Handler(android.os.Looper.getMainLooper())
    private val refreshRunnable = object : Runnable {
        override fun run() {
            try {
                Log.d(TAG, "Pengecekan periodik token GoBiz dari MikhPayListenerService...")
                GobizTokenManager.checkAndSilentRefresh(applicationContext)
            } catch (e: Exception) {
                Log.e(TAG, "Error pada periodic GoBiz token refresh: ${e.message}")
            }
            // Jadwalkan pengecekan ulang setiap 1 jam (GobizTokenManager akan mengeksekusi jika sudah >= 6 jam)
            refreshHandler.postDelayed(this, 60 * 60 * 1000L)
        }
    }

    // H-07: pemrosesan notifikasi (termasuk regex) TIDAK di thread binder
    // listener — workerExecutor satu thread + parseExecutor untuk regex
    // dengan timeout, agar regex lambat tidak menggantung service.
    private val workerExecutor = Executors.newSingleThreadExecutor()
    private val parseExecutor = Executors.newSingleThreadExecutor()
    private val retryHandler = android.os.Handler(android.os.Looper.getMainLooper())
    private val retryRunnable = Runnable { WebhookQueue.flush(applicationContext) }

    override fun onListenerConnected() {
        super.onListenerConnected()
        Log.i(TAG, "MikhPay Notification Listener service terhubung.")
        LastActive.record(applicationContext)
        // Mulai periodic check setelah 15 detik service terhubung
        refreshHandler.removeCallbacks(refreshRunnable)
        refreshHandler.postDelayed(refreshRunnable, 15_000L)
        // H-03: coba kirim antrean yang tertunda dari sesi sebelumnya.
        WebhookQueue.flush(applicationContext)
    }

    override fun onListenerDisconnected() {
        super.onListenerDisconnected()
        refreshHandler.removeCallbacks(refreshRunnable)
        retryHandler.removeCallbacks(retryRunnable)
    }

    override fun onDestroy() {
        super.onDestroy()
        refreshHandler.removeCallbacks(refreshRunnable)
        retryHandler.removeCallbacks(retryRunnable)
        workerExecutor.shutdownNow()
        parseExecutor.shutdownNow()
    }

    override fun onNotificationPosted(sbn: StatusBarNotification) {
        // Serahkan ke worker thread — jangan kerjakan regex / I/O di thread binder.
        workerExecutor.execute { processNotification(sbn) }
    }

    private fun processNotification(sbn: StatusBarNotification) {
        val packageName = sbn.packageName

        // Migrasi kredensial ke penyimpanan terenkripsi (K-01); idempotent.
        SecurePrefs.migrateIfNeeded(this)

        // Load Settings
        val sharedPref = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        val webhookUrl = sharedPref.getString("webhook_url", "") ?: ""
        val apiKey = SecurePrefs.getApiKey(this)
        val whitelistStr = sharedPref.getString("package_whitelist", "") ?: ""
        val customRegexStr = sharedPref.getString("custom_regex", "") ?: ""

        if (webhookUrl.isEmpty()) {
            Log.w(TAG, "Webhook URL not configured, ignoring notification.")
            return
        }

        // Parse Whitelist Packages
        val whitelist = whitelistStr.split(",").map { it.trim() }.filter { it.isNotEmpty() }

        // Check if the source application is in the whitelisted packages
        val isWhitelisted = whitelist.any { it.equals(packageName, ignoreCase = true) }
        if (!isWhitelisted) {
            Log.d(TAG, "Notification from ignored package: $packageName")
            return
        }

        // Listener masih hidup: catat aktivitas (K3).
        LastActive.record(this)

        // Extract Notification Content
        val extras = sbn.notification.extras
        val title = extras.getString(Notification.EXTRA_TITLE, "") ?: ""
        val text = extras.getCharSequence(Notification.EXTRA_TEXT, "")?.toString() ?: ""
        val timestamp = sbn.postTime / 1000

        // K1: notifikasi simulasi dari paket sendiri yang bertanda [SIMULASI] TIDAK
        // diteruskan ke webhook — hanya dicatat di log lokal sebagai SIMULASI.
        if (packageName.equals(this.packageName, ignoreCase = true) &&
            (title.contains("[SIMULASI]") || text.contains("[SIMULASI]"))
        ) {
            val simAmount = extractAmountWithTimeout(title, text, customRegexStr) ?: "-"
            Log.i(TAG, "Notifikasi simulasi diterima — tidak diteruskan ke webhook.")
            saveLog("SIMULASI", packageName, simAmount, "Simulasi — bukan pembayaran nyata, tidak diteruskan ke server.")
            return
        }

        // H-02: filter arah dana KONSERVATIF — hanya tolak bila jelas-jelas BUKAN
        // uang masuk. Notifikasi yang meragukan TIDAK PERNAH diblokir: lebih baik
        // satu pembayaran masuk diteruskan lalu server yang mencocokkan nominal
        // dengan order pending, daripada pembayaran nyata hilang karena filter.
        val outgoingKeyword = findOutgoingKeyword(title, text)
        if (outgoingKeyword != null) {
            Log.i(TAG, "Notifikasi dari $packageName ditolak filter arah dana (kata kunci: $outgoingKeyword).")
            saveLog("DITOLAK", packageName, "-", "Ditolak: terindikasi uang keluar (kata kunci: \"$outgoingKeyword\") — bukan pembayaran masuk.")
            return
        }
        if (sbn.notification.flags and Notification.FLAG_ONGOING_EVENT != 0) {
            Log.i(TAG, "Notifikasi dari $packageName ditolak: masih berjalan (ongoing).")
            saveLog("DITOLAK", packageName, "-", "Ditolak: notifikasi masih berjalan (ongoing) — bukan pembayaran selesai.")
            return
        }
        if (sbn.notification.flags and Notification.FLAG_GROUP_SUMMARY != 0) {
            Log.i(TAG, "Notifikasi dari $packageName ditolak: ringkasan grup.")
            saveLog("DITOLAK", packageName, "-", "Ditolak: ringkasan grup — bukan notifikasi pembayaran tunggal.")
            return
        }

        // H-06: logcat TIDAK PERNAH berisi judul/isi notifikasi lengkap.
        Log.d(TAG, "Memproses notifikasi dari $packageName.")

        // Parse Amount using Regular Expressions (H-07: di thread background + timeout)
        val amount = extractAmountWithTimeout(title, text, customRegexStr)
        if (amount == null) {
            Log.w(TAG, "Gagal membaca nominal dari notifikasi $packageName.")
            saveLog("FAILED", packageName, "-", "Gagal membaca nominal dari notifikasi.")
            return
        }

        Log.i(TAG, "Nominal Rp $amount dari $packageName — meneruskan ke server.")

        // Construct Payload & Send Webhook
        val eventId = "${sbn.key}_${sbn.postTime}_${amount}"
        forwardWebhook(webhookUrl, apiKey, amount, packageName, title, text, timestamp, eventId)

        // H-03: kesempatan kirim ulang antrean yang sudah jatuh tempo.
        WebhookQueue.flush(this)
    }

    override fun onNotificationRemoved(sbn: StatusBarNotification) {
        // No action needed on notification dismiss/remove
    }

    /**
     * H-02: kata kunci arah KELUAR. Hanya frasa yang jelas-jelas berarti uang
     * keluar / transfer terkirim / gagal — diperiksa pada judul+teks sebelum
     * parse nominal. Sengaja TIDAK memakai kata "transfer" sendirian:
     * "Transfer masuk Rp ..." adalah pembayaran masuk yang sah.
     * Daftar ini konservatif; teks yang tidak mengandung satu pun frasa di
     * bawah ini tetap diteruskan (server mencocokkan nominal ke order pending).
     */
    private fun findOutgoingKeyword(title: String, body: String): String? {
        val combined = "$title $body".lowercase()
        for (keyword in OUTGOING_KEYWORDS) {
            if (combined.contains(keyword)) return keyword
        }
        return null
    }

    /**
     * H-07: jalankan parsing di thread background dengan timeout 2 detik.
     * Regex kustom yang valid tapi lambat (backtracking) tidak boleh
     * menggantung service — bila timeout, lewati notifikasi ini.
     */
    private fun extractAmountWithTimeout(title: String, body: String, customRegexStr: String): String? {
        val future = parseExecutor.submit<String?> { extractAmount(title, body, customRegexStr) }
        return try {
            future.get(2, TimeUnit.SECONDS)
        } catch (e: TimeoutException) {
            future.cancel(true)
            Log.w(TAG, "Parsing nominal timeout (> 2 dtk) — notifikasi dilewati.")
            null
        } catch (_: Exception) {
            null
        }
    }

    /**
     * Extracts numerical payment amount from notification text.
     * Supports formats like: Rp 10.045, Rp. 10.045, IDR 10,045, or raw 10.045 / 10045
     *
     * H-07: (1) teks dipotong maks. 500 karakter sebelum regex apa pun;
     * (2) Regex 2 (angka tanpa prefix Rp/IDR) HANYA jalan bila teks mengandung
     * konteks "uang masuk" (masuk/terima/credit/received) — nomor referensi,
     * nomor HP, atau kode OTP tanpa konteks itu tidak lagi ter-parse sebagai
     * nominal. Regex 1 (prefix Rp/IDR eksplisit) tidak butuh konteks tambahan
     * karena prefix itu sendiri sudah konteks uang.
     */
    private fun extractAmount(title: String, body: String, customRegexStr: String): String? {
        val fullText = "$title $body".take(MAX_TEXT_LENGTH)

        // Regex 0: Try custom regex first if configured by user
        if (customRegexStr.isNotEmpty()) {
            try {
                val customRegex = Regex(customRegexStr, RegexOption.IGNORE_CASE)
                val match = customRegex.find(fullText)
                if (match != null) {
                    val matchedVal = if (match.groupValues.size > 1) match.groupValues[1] else match.value
                    return matchedVal.replace(".", "").replace(",", "").trim()
                }
            } catch (e: Exception) {
                Log.e(TAG, "Invalid custom Regex: ${e.message}")
            }
        }

        // Regex 1: Matches Rp/IDR prefix (e.g. Rp 10.045 or Rp. 10.045 or IDR 10,000)
        val rpRegex = Regex("""(?:Rp\.?|IDR)\s*([0-9]{1,3}(?:\.[0-9]{3})+|[0-9]{1,3}(?:,[0-9]{3})+|[0-9]+)""", RegexOption.IGNORE_CASE)
        var match = rpRegex.find(fullText)
        if (match != null) {
            return match.groupValues[1].replace(".", "").replace(",", "").trim()
        }

        // Regex 2: hanya bila ada konteks "uang masuk" — tanpa konteks, angka
        // 4-8 digit (nomor referensi / HP / OTP) TIDAK dianggap nominal.
        val lowerText = fullText.lowercase()
        if (!INCOMING_CONTEXT_KEYWORDS.any { lowerText.contains(it) }) {
            return null
        }
        val digitRegex = Regex("""\b([0-9]{1,3}(?:\.[0-9]{3})+|[0-9]{1,3}(?:,[0-9]{3})+)\b""")
        match = digitRegex.find(fullText)
        if (match != null) {
            return match.groupValues[1].replace(".", "").replace(",", "").trim()
        }

        return null
    }

    private fun forwardWebhook(
        url: String,
        apiKey: String,
        amount: String,
        sender: String,
        title: String,
        body: String,
        timestamp: Long,
        eventId: String
    ) {
        // K-03: http ke host publik DITOLAK — jangan kirim (API key ikut di body).
        // http privat (IP lokal) dan https lolos; URL tidak valid juga ditolak.
        if (!UrlPolicy.isAllowed(url)) {
            Log.w(TAG, "Webhook ditolak: URL memakai http:// ke host publik — kredensial tidak dikirim tanpa enkripsi.")
            saveLog("FAILED", sender, amount, "Ditolak: Webhook URL memakai http:// ke server publik. Pakai https:// atau IP lokal (192.168.x.x).", eventId)
            return
        }

        val json = JSONObject()
        json.put("amount", amount)
        json.put("sender", sender)
        json.put("title", title)
        json.put("body", body)
        json.put("timestamp", timestamp)
        json.put("event_id", eventId)
        json.put("api_key", apiKey)

        val requestBody = json.toString().toRequestBody("application/json; charset=utf-8".toMediaTypeOrNull())
        // H-01: API key hanya lewat header X-API-Key + body JSON — TIDAK lewat
        // query string URL (URL tercatat di access log server/proxy).
        val request = Request.Builder()
            .url(url)
            .addHeader("X-API-Key", apiKey)
            .post(requestBody)
            .build()

        client.newCall(request).enqueue(object : Callback {
            override fun onFailure(call: Call, e: IOException) {
                // H-06: logcat hanya status — tanpa URL dan tanpa isi pesan error mentah.
                Log.e(TAG, "Gagal mengirim webhook ($sender, Rp $amount): koneksi gagal.")
                // H-03: masuk antrean — dikirim ulang otomatis dengan backoff (maks. 24 jam).
                WebhookQueue.enqueue(this@MikhPayListenerService, url, amount, sender, timestamp, eventId)
                saveLog("FAILED", sender, amount, "Gagal koneksi ke server — masuk antrean, dikirim ulang otomatis.", eventId)
                retryHandler.removeCallbacks(retryRunnable)
                retryHandler.postDelayed(retryRunnable, 30_000L)
            }

            override fun onResponse(call: Call, response: Response) {
                val code = response.code
                // H-06: isi respons server TIDAK ditulis ke logcat; ringkasannya
                // (maks. 300 karakter) hanya disimpan sebagai "detail" log lokal
                // yang tersembunyi di balik "Lihat detail" (H4).
                val respBody = response.body?.string() ?: ""
                response.close()
                if (response.isSuccessful) {
                    Log.i(TAG, "Webhook terkirim ($sender, Rp $amount).")
                    saveLog("SUCCESS", sender, amount, "Berhasil terkirim.", eventId, respBody.take(MAX_DETAIL_LENGTH))
                    LastActive.record(this@MikhPayListenerService)
                    triggerSuccessFeedback()
                } else if (code in 500..599) {
                    Log.e(TAG, "Server error HTTP $code ($sender, Rp $amount) — masuk antrean.")
                    WebhookQueue.enqueue(this@MikhPayListenerService, url, amount, sender, timestamp, eventId)
                    saveLog("FAILED", sender, amount, "Server error (HTTP $code) — masuk antrean, dikirim ulang otomatis.", eventId, respBody.take(MAX_DETAIL_LENGTH))
                    retryHandler.removeCallbacks(retryRunnable)
                    retryHandler.postDelayed(retryRunnable, 30_000L)
                } else {
                    Log.e(TAG, "Server menolak webhook HTTP $code ($sender, Rp $amount) — tidak dikirim ulang.")
                    saveLog("ERROR", sender, amount, "Server menolak (HTTP $code).", eventId, respBody.take(MAX_DETAIL_LENGTH))
                }
            }
        })
    }

    private fun saveLog(status: String, sender: String, amount: String, message: String, eventId: String? = null, detail: String? = null) {
        val sharedPref = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        val logsStr = sharedPref.getString("notification_logs", "[]") ?: "[]"
        try {
            val jsonArray = org.json.JSONArray(logsStr)
            val log = JSONObject().apply {
                put("timestamp", System.currentTimeMillis())
                put("status", status)
                put("sender", sender)
                put("amount", amount)
                put("message", message)
                if (eventId != null) put("event_id", eventId)
                if (!detail.isNullOrEmpty()) put("detail", detail)
            }
            val newArray = org.json.JSONArray()
            newArray.put(log)
            for (i in 0 until minOf(jsonArray.length(), 19)) {
                newArray.put(jsonArray.getJSONObject(i))
            }
            sharedPref.edit().putString("notification_logs", newArray.toString()).apply()
        } catch (e: Exception) {
            Log.e(TAG, "Failed to save log: ${e.message}")
        }
    }

    private fun triggerSuccessFeedback() {
        try {
            if (android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.S) {
                val vibratorManager = getSystemService(Context.VIBRATOR_MANAGER_SERVICE) as android.os.VibratorManager
                vibratorManager.defaultVibrator.vibrate(android.os.VibrationEffect.createOneShot(150, android.os.VibrationEffect.DEFAULT_AMPLITUDE))
            } else {
                @Suppress("DEPRECATION")
                val vibrator = getSystemService(Context.VIBRATOR_SERVICE) as android.os.Vibrator
                @Suppress("DEPRECATION")
                vibrator.vibrate(150)
            }
        } catch (e: Exception) {
            Log.e(TAG, "Feedback trigger error: ${e.message}")
        }
    }

    companion object {
        /** H-07: maks. panjang teks notifikasi yang diproses regex. */
        private const val MAX_TEXT_LENGTH = 500

        /** H-04/H-06: maks. panjang detail respons server yang disimpan di log lokal. */
        private const val MAX_DETAIL_LENGTH = 300

        /**
         * H-02: frasa arah keluar — hanya yang jelas-jelas berarti uang keluar.
         * "transfer" sendirian sengaja TIDAK ada di daftar ("Transfer masuk"
         * adalah pembayaran masuk yang sah).
         */
        private val OUTGOING_KEYWORDS = listOf(
            "transfer ke",
            "kirim",
            "penarikan",
            "pencairan",
            "refund",
            "gagal",
            "uang keluar",
            "saldo berkurang",
            "debit",
            "ditarik"
        )

        /** H-07: konteks "uang masuk" yang wajib ada sebelum Regex 2 jalan. */
        private val INCOMING_CONTEXT_KEYWORDS = listOf(
            "masuk",
            "terima",
            "credit",
            "received"
        )
    }
}
