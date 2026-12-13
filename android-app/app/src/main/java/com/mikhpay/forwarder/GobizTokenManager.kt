package com.mikhpay.forwarder

import android.Manifest
import android.app.AlarmManager
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.os.Handler
import android.os.SystemClock
import android.os.Looper
import android.util.Log
import android.webkit.CookieManager
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import androidx.core.app.NotificationCompat
import androidx.core.content.ContextCompat
import okhttp3.*
import org.json.JSONObject
import java.io.IOException
import java.util.regex.Pattern

/**
 * Singleton manager to perform Silent Auto-Refresh of GoBiz access_token using a headless WebView.
 * Runs in background without interrupting the user.
 */
object GobizTokenManager {

    private const val TAG = "GobizTokenManager"
    const val PREFS_NAME = "MikhPaySettings"
    const val KEY_LAST_REFRESH_TIME = "last_gobiz_refresh_time"
    const val KEY_GOBIZ_SESSION_ACTIVE = "gobiz_session_active"
    const val KEY_LAST_REFRESH_STATUS = "last_gobiz_refresh_status"
    const val KEY_LAST_TOKEN_DEAD_NOTIF_TIME = "last_token_dead_notif_time"
    const val TOKEN_DEAD_NOTIFICATION_ID = 1001
    const val KEY_LAST_REFRESH_REMINDER_NOTIF_TIME = "last_refresh_reminder_notif_time"
    // Kegagalan silent refresh berturut-turut (timeout). Notifikasi token
    // mati hanya sesudah 2x beruntun; sukses/login manual mereset ke 0.
    const val KEY_REFRESH_FAIL_COUNT = "gobiz_refresh_fail_count"
    // Diagnostik percobaan refresh terakhir (TANPA nilai token): jam
    // percobaan, kategori URL akhir, keadaan token terlihat, ada/tidaknya
    // refresh_token. Ditampilkan ringkas di tab GoBiz.
    const val KEY_LAST_ATTEMPT_TIME = "gobiz_last_attempt_time"
    const val KEY_DIAG_URL_CATEGORY = "gobiz_diag_url_category"
    const val KEY_DIAG_TOKEN_STATE = "gobiz_diag_token_state"
    const val KEY_DIAG_REFRESH_PRESENT = "gobiz_diag_refresh_present"
    // Jeda antar-kegagalan: sesudah gagal, pemicu mana pun (alarm/Handler/
    // onResume) tidak mencoba lagi sebelum jeda ini lewat, agar 2 kegagalan
    // beruntun benar-benar terpisah waktu — bukan 3 menit kemudian.
    // Sync Ulang paksa pengguna (force) dikecualikan.
    const val KEY_LAST_FAIL_TIME = "gobiz_last_fail_time"
    // Terakhir terbukti sesi hidup tapi token belum berotasi: percobaan
    // berikutnya menunggu siklus refresh berikut, bukan tiap pemicu.
    const val KEY_LAST_ALIVE_CHECK_TIME = "gobiz_last_alive_check_time"
    const val REFRESH_REMINDER_NOTIFICATION_ID = 1002
    private const val TOKEN_DEAD_CHANNEL_ID = "mikhpay_token_channel"
    const val KEY_LAST_ACCESS_TOKEN = "last_gobiz_access_token"

    // Interval refresh otomatis: 2 jam. Umur SESI GoBiz terbukti hanya
    // ~6 jam (login 06:08 gagal refresh 12:08; login 12:44 gagal 19:10),
    // jadi interval 6 jam selalu datang sesudah sesi lewat umur dan tidak
    // pernah ada kesempatan refresh saat sesi masih hidup. Percobaan tiap
    // 2 jam datang selagi sesi hidup; bila refresh berhasil memperpanjang
    // sesi, sesi bisa terjaga terus. Jangan di bawah 2 jam (pola bot).
    private const val REFRESH_INTERVAL_MS = 2 * 60 * 60 * 1000L

    // Anti-spam notifikasi token mati + pengingat: TETAP 6 jam, terpisah
    // dari interval refresh — interval yang lebih rapat tidak boleh membuat
    // notifikasi ikut 3x lebih sering.
    private const val NOTIF_ANTI_SPAM_MS = 6 * 60 * 60 * 1000L

    // Pengingat membuka aplikasi: tampil bila refresh sukses terakhir sudah
    // lebih dari 5 jam lalu (2 siklus refresh 2 jam lewat + tenggang 1 jam
    // untuk alarm tidak eksak / refresh diam yang mungkin sedang berjalan).
    // Token sendiri baru kedaluwarsa ~24 jam, jadi pengingat ini datang
    // jauh sebelum verifikasi GoPay benar-benar gagal.
    private const val REFRESH_REMINDER_THRESHOLD_MS = 5 * 60 * 60 * 1000L

    // Jeda wajib sesudah kegagalan refresh sebelum percobaan berikutnya.
    private const val FAIL_RETRY_GAP_MS = 45 * 60 * 1000L

    // Jendela polling penangkapan token: 24 detik NYATA sejak portal
    // dimuat, dihitung dari waktu berlalu — bukan jumlah panggilan polling.
    private const val POLL_WINDOW_MS = 24_000L
    private const val POLL_INTERVAL_MS = 2_000L
    const val GOBIZ_PORTAL_URL = "https://portal.gofoodmerchant.co.id/"
    const val GOBIZ_USER_AGENT = "Mozilla/5.0 (Linux; Android 12; Mobile) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Mobile Safari/537.36"

    /**
     * H-04: allowlist domain GoBiz untuk WebView login & ekstraksi token.
     * Hanya portal resmi + domain Gojek/GoBiz — navigasi/ekstraksi di luar
     * daftar ini tidak diizinkan. Bila alur login GoBiz resmi memakai host
     * lain, tambahkan host itu ke sini (bukan membuka semua domain).
     */
    private val GOBIZ_HOSTS = listOf(
        "portal.gofoodmerchant.co.id",
        "app.gobiz.co.id",
        "gojek.com",
        "gofoodmerchant.co.id",
        "gobiz.co.id"
    )

    /** true bila URL memakai host GoBiz resmi (host persis atau subdomainnya). */
    fun isGobizHost(url: String?): Boolean {
        if (url.isNullOrEmpty()) return false
        val host = try {
            java.net.URI(url).host?.lowercase() ?: return false
        } catch (_: Exception) {
            return false
        }
        return GOBIZ_HOSTS.any { allowed -> host == allowed || host.endsWith(".$allowed") }
    }

    @Volatile
    private var isRefreshing = false
    private var headlessWebView: WebView? = null
    private var timeoutHandler: Handler? = null
    private var checkCookieRunnable: Runnable? = null

    /**
     * Checks if silent refresh is needed based on elapsed time (> 2 jam) or force flag.
     */
    fun checkAndSilentRefresh(context: Context, force: Boolean = false, onResult: ((Boolean, String) -> Unit)? = null) {
        val sharedPref = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
        val webhookUrl = sharedPref.getString("webhook_url", "") ?: ""
        // H6: upload token ke api.php?action=update_gopay_token hanya
        // menerima API key admin — bukan token webhook QRIS.
        val apiKey = SecurePrefs.getAdminApiKey(context)
        val lastRefreshTime = sharedPref.getLong(KEY_LAST_REFRESH_TIME, 0L)
        val isSessionActive = sharedPref.getBoolean(KEY_GOBIZ_SESSION_ACTIVE, false)

        if (webhookUrl.isEmpty() || apiKey.isEmpty()) {
            Log.d(TAG, "Webhook URL atau API Key Admin belum diatur. Melewati auto-refresh.")
            onResult?.invoke(false, "Webhook URL / API Key Admin belum diatur")
            return
        }

        // K-03: token GoBiz tidak pernah dikirim ke host publik via http.
        if (!UrlPolicy.isAllowed(webhookUrl)) {
            Log.w(TAG, "Auto-refresh dibatalkan: Webhook URL memakai http:// ke host publik.")
            onResult?.invoke(false, "Webhook URL http publik diblokir")
            return
        }

        val elapsed = System.currentTimeMillis() - lastRefreshTime
        if (!force && !isSessionActive && lastRefreshTime == 0L) {
            // Pengguna belum pernah login di WebView
            Log.d(TAG, "Belum ada sesi GoBiz aktif. Silakan login manual terlebih dahulu.")
            onResult?.invoke(false, "Belum pernah login GoBiz")
            return
        }

        if (!force && elapsed < REFRESH_INTERVAL_MS) {
            val hoursLeft = (REFRESH_INTERVAL_MS - elapsed) / (1000 * 60 * 60)
            Log.d(TAG, "Token GoBiz masih segar (diperbarui ${(elapsed / (1000 * 60))} menit lalu). Refresh berikutnya dalam ~${hoursLeft + 1} jam.")
            onResult?.invoke(false, "Token masih aktif")
            return
        }

        if (!force) {
            val nowMs = System.currentTimeMillis()
            // Sesi terbukti hidup tapi token belum berotasi pada siklus ini:
            // tunggu siklus refresh berikut, jangan memuat portal tiap pemicu.
            val lastAliveCheck = sharedPref.getLong(KEY_LAST_ALIVE_CHECK_TIME, 0L)
            if (lastAliveCheck > 0L && nowMs - lastAliveCheck < REFRESH_INTERVAL_MS) {
                Log.d(TAG, "Sesi GoBiz hidup, token belum berotasi; menunggu siklus berikutnya.")
                onResult?.invoke(false, "Sesi hidup, token belum berotasi")
                return
            }
            // Jeda antar-kegagalan 45 menit untuk semua pemicu otomatis.
            val lastFail = sharedPref.getLong(KEY_LAST_FAIL_TIME, 0L)
            if (lastFail > 0L && nowMs - lastFail < FAIL_RETRY_GAP_MS) {
                Log.d(TAG, "Refresh gagal baru-baru ini; menunggu jeda antar-kegagalan.")
                onResult?.invoke(false, "Menunggu jeda sesudah kegagalan refresh")
                return
            }
        }

        if (isRefreshing) {
            Log.d(TAG, "Silent refresh sedang berlangsung...")
            onResult?.invoke(false, "Proses refresh sedang berjalan")
            return
        }

        Log.i(TAG, "Memulai Silent Auto-Refresh Token GoBiz via Headless WebView...")
        startHeadlessRefresh(context.applicationContext, webhookUrl, apiKey, onResult)
    }

    /**
     * Spawns a headless WebView on the Main Looper to silently hit GoBiz portal and capture refreshed cookies.
     */
    private fun startHeadlessRefresh(
        appContext: Context,
        webhookUrl: String,
        apiKey: String,
        onResult: ((Boolean, String) -> Unit)?
    ) {
        Handler(Looper.getMainLooper()).post {
            if (isRefreshing) return@post
            isRefreshing = true

            try {
                // Bersihkan instance lama jika ada
                destroyHeadlessWebView()

                val webView = WebView(appContext)
                headlessWebView = webView

                val settings = webView.settings
                settings.javaScriptEnabled = true
                settings.domStorageEnabled = true
                settings.databaseEnabled = true
                settings.cacheMode = WebSettings.LOAD_DEFAULT
                // H-04: konten campur tidak diizinkan + third-party cookies mati,
                // sama seperti WebView login (hanya memuat portal GoBiz).
                settings.mixedContentMode = WebSettings.MIXED_CONTENT_NEVER_ALLOW
                settings.userAgentString = GOBIZ_USER_AGENT

                val cookieManager = CookieManager.getInstance()
                cookieManager.setAcceptCookie(true)
                cookieManager.setAcceptThirdPartyCookies(webView, false)

                val oldToken = SecurePrefs.getLastGobizToken(appContext)
                // JANGAN hapus access_token (cookie/storage) sebelum token
                // pengganti terbukti tertangkap. Cara lama menghapus cookie
                // dulu; bila penangkapan gagal, sesi tertinggal logout
                // (login 19:37, sesi hilang 21:40, Sync Ulang mendarat di
                // halaman login). Portal dimuat apa adanya: SPA merotasi
                // token bila memang waktunya, dan token yang terbaca
                // dibandingkan dengan token lama tanpa merusak sesi.

                var tokenCaptured = false
                var finished = false
                var sawSameToken = false
                var sawAnyToken = false
                var sawRefreshToken = false
                var extractInFlight = false
                // URL akhir WebView (hanya di memori, tidak ditulis ke log —
                // H-06) untuk membedakan sebab gagal: redirect ke halaman
                // login = sesi mati sungguhan; tetap di portal tapi token
                // tidak muncul = lambat/offline.
                var lastFinalUrl: String? = null

                appContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
                    .edit().putLong(KEY_LAST_ATTEMPT_TIME, System.currentTimeMillis()).apply()

                // SATU rantai polling saja, dijadwalkan dari sini; onPageFinished
                // TIDAK menambah rantai. Batasnya waktu berlalu nyata
                // (POLL_WINDOW_MS sejak portal dimuat), bukan jumlah panggilan,
                // jadi redirect SPA berkali-kali tidak menghabiskan percobaan
                // dalam hitungan detik.
                timeoutHandler = Handler(Looper.getMainLooper())
                val pollStartElapsed = SystemClock.elapsedRealtime()

                fun finishOutcome() {
                    if (finished || tokenCaptured || !isRefreshing) return
                    finished = true
                    // Flush cookie juga pada jalur gagal: bila SPA sempat
                    // merotasi refresh token saat portal dimuat, hasil
                    // rotasinya tidak hilang saat proses dimatikan.
                    cookieManager.flush()
                    val sessionDead = isLoginUrl(lastFinalUrl)
                    val urlCategory = if (sessionDead) "login" else "portal"
                    val tokenState = when {
                        sawSameToken -> "sama"
                        sawAnyToken -> "baru"
                        else -> "tidak ada"
                    }
                    if (sawSameToken && !sessionDead) {
                        // Token sama + halaman portal = sesi HIDUP, token
                        // belum berotasi. Bukan kegagalan: jangan vonis mati,
                        // jangan upload token lama seolah segar (waktu sukses
                        // tidak diperbarui palsu), coba lagi siklus berikut.
                        with(appContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE).edit()) {
                            putLong(KEY_LAST_ALIVE_CHECK_TIME, System.currentTimeMillis())
                            putInt(KEY_REFRESH_FAIL_COUNT, 0)
                            putString(KEY_LAST_REFRESH_STATUS, "Sesi hidup, token belum berotasi — dicoba lagi siklus berikutnya")
                            apply()
                        }
                        saveDiag(appContext, urlCategory, tokenState, sawRefreshToken)
                        Log.i(TAG, "Sesi GoBiz hidup, token belum berotasi; menunggu siklus berikutnya.")
                        cleanup(false, "Sesi hidup, token belum berotasi", onResult)
                        return
                    }
                    val failCount = recordRefreshFailure(appContext, sessionDead)
                    saveDiag(appContext, urlCategory, tokenState, sawRefreshToken)
                    Log.w(TAG, "Timeout Silent Refresh: token baru tidak muncul dalam 24 detik (sesiMati=$sessionDead, gagalBeruntun=$failCount).")
                    // Retry sebelum vonis: kegagalan pertama bisa offline/
                    // lambat sesaat. Percobaan berikutnya terpisah jeda
                    // FAIL_RETRY_GAP_MS; notifikasi token mati hanya sesudah
                    // 2 kegagalan berturut-turut yang terpisah jeda itu.
                    if (failCount >= 2) {
                        notifyTokenDead(appContext)
                    }
                    cleanup(
                        false,
                        if (sessionDead) "Sesi GoBiz kedaluwarsa" else "Portal GoBiz lambat/offline",
                        onResult
                    )
                }

                checkCookieRunnable = object : Runnable {
                    override fun run() {
                        if (tokenCaptured || finished || !isRefreshing) return
                        if (extractInFlight) {
                            // Ekstraksi sebelumnya belum kembali; tetap satu
                            // rantai, cek lagi sebentar lagi.
                            timeoutHandler?.postDelayed(this, 500L)
                            return
                        }
                        extractInFlight = true
                        extractTokensFromWebView(webView, cookieManager) { token, refreshToken ->
                            extractInFlight = false
                            if (tokenCaptured || finished || !isRefreshing) return@extractTokensFromWebView
                            if (refreshToken.length > 15) sawRefreshToken = true
                            if (token.length > 20) {
                                sawAnyToken = true
                                if (token != oldToken) {
                                    // Token pengganti terbukti tertangkap:
                                    // baru sekarang upload + flush.
                                    tokenCaptured = true
                                    cookieManager.flush()
                                    saveDiag(appContext, if (isLoginUrl(lastFinalUrl)) "login" else "portal", "baru", sawRefreshToken)
                                    Log.i(TAG, "Token GoBiz baru berhasil tertangkap secara silent!")
                                    uploadRefreshedToken(appContext, webhookUrl, apiKey, token, refreshToken, onResult)
                                    return@extractTokensFromWebView
                                }
                                // Token sama dengan lama: sesi mungkin hidup,
                                // beri SPA waktu penuh jendela polling untuk
                                // merotasi sebelum menyimpulkan.
                                sawSameToken = true
                            }
                            if (SystemClock.elapsedRealtime() - pollStartElapsed >= POLL_WINDOW_MS) {
                                finishOutcome()
                            } else {
                                timeoutHandler?.postDelayed(this, POLL_INTERVAL_MS)
                            }
                        }
                    }
                }

                webView.webViewClient = object : WebViewClient() {
                    override fun onPageFinished(view: WebView?, url: String?) {
                        // H-06: URL halaman tidak ditulis ke log; hanya
                        // disimpan di memori untuk vonis sebab gagal.
                        // TIDAK menjalankan polling dari sini — rantai
                        // polling tunggal sudah berjalan terjadwal.
                        lastFinalUrl = url
                        Log.d(TAG, "Headless WebView selesai memuat halaman GoBiz.")
                    }
                }

                // Pengaman: bila callback ekstraksi tidak pernah kembali,
                // vonis tetap jatuh sesudah jendela polling + tenggang.
                timeoutHandler?.postDelayed({ finishOutcome() }, POLL_WINDOW_MS + 4_000L)

                // Mulai muat URL GoBiz
                webView.loadUrl(GOBIZ_PORTAL_URL)
                // Mulai polling cookie pertama setelah 2.5 detik
                timeoutHandler?.postDelayed(checkCookieRunnable!!, 2500L)

            } catch (e: Exception) {
                Log.e(TAG, "Error saat inisialisasi Headless WebView: ${e.message}")
                cleanup(false, "Error: ${e.message}", onResult)
            }
        }
    }

    /**
     * Mengunggah token baru ke server MikhPay via api.php?action=update_gopay_token
     */
    private fun uploadRefreshedToken(
        context: Context,
        webhookUrl: String,
        apiKey: String,
        token: String,
        refreshToken: String,
        onResult: ((Boolean, String) -> Unit)?
    ) {
        // K-03: token GoBiz (termasuk refresh_token) tidak pernah dikirim ke host publik via http.
        if (!UrlPolicy.isAllowed(webhookUrl)) {
            Log.e(TAG, "Upload token diblokir: Webhook URL memakai http:// ke host publik.")
            saveRefreshStatus(context, "Diblokir: URL http publik")
            cleanup(false, "Webhook URL http publik diblokir", onResult)
            return
        }
        if (UrlPolicy.isHttpPrivate(webhookUrl)) {
            Log.w(TAG, "Peringatan: token dikirim lewat http:// tanpa enkripsi (server lokal).")
        }

        val apiUrl = resolveApiUrl(webhookUrl)
        val client = OkHttpClient.Builder().build()
        val formBody = FormBody.Builder()
            .add("token", token)
            .add("refresh_token", refreshToken)
            .add("api_key", apiKey)
            .build()

        // H-01: API key hanya lewat header X-API-Key + body form — TIDAK lewat
        // query string URL (URL tercatat di access log server/proxy).
        val request = Request.Builder()
            .url(apiUrl)
            .addHeader("X-API-Key", apiKey)
            .post(formBody)
            .build()

        client.newCall(request).enqueue(object : Callback {
            override fun onFailure(call: Call, e: IOException) {
                Log.e(TAG, "Gagal mengunggah refreshed token ke server MikhPay: ${e.message}")
                saveRefreshStatus(context, "Gagal kirim ke server: ${e.message}")
                cleanup(false, "Gagal koneksi ke server MikhPay", onResult)
            }

            override fun onResponse(call: Call, response: Response) {
                val respBody = response.body?.string() ?: ""
                var success = false
                var msg = "Server error"

                if (response.isSuccessful) {
                    try {
                        val json = JSONObject(respBody)
                        if (json.optString("status") == "success") {
                            success = true
                            msg = "Silent Auto-Refresh Berhasil"
                            val sharedPref = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
                            with(sharedPref.edit()) {
                                putLong(KEY_LAST_REFRESH_TIME, System.currentTimeMillis())
                                putBoolean(KEY_GOBIZ_SESSION_ACTIVE, true)
                                putString(KEY_LAST_REFRESH_STATUS, "Sukses diperbarui")
                                // Episode kegagalan selesai: reset anti-spam
                                // notifikasi token mati.
                                putLong(KEY_LAST_TOKEN_DEAD_NOTIF_TIME, 0L)
                                putLong(KEY_LAST_REFRESH_REMINDER_NOTIF_TIME, 0L)
                                putInt(KEY_REFRESH_FAIL_COUNT, 0)
                                putLong(KEY_LAST_FAIL_TIME, 0L)
                                putLong(KEY_LAST_ALIVE_CHECK_TIME, 0L)
                                apply()
                            }
                            // Token akses disimpan terenkripsi (K-01); bila enkripsi gagal,
                            // token tidak disimpan lokal — server sudah memegang token itu.
                            SecurePrefs.putLastGobizToken(context, token)
                            cancelTokenDeadNotification(context)
                            cancelRefreshReminderNotification(context)
                            Log.i(TAG, "Token GoBiz di server MikhPay berhasil diperbarui secara otomatis di background!")
                        } else {
                            // H-06: pesan server dipotong — jangan simpan JSON mentah ke status.
                            msg = json.optString("message", "").take(120).ifEmpty { "Server menolak sinkronisasi" }
                        }
                    } catch (e: Exception) {
                        msg = "Respon server tidak valid"
                    }
                } else {
                    // H-06: isi respons server tidak disimpan mentah ke status —
                    // hanya kode HTTP, agar layar utama tidak menampilkan JSON mentah.
                    msg = "Server menolak (HTTP ${response.code})"
                }

                saveRefreshStatus(context, if (success) "Sukses diperbarui" else "Gagal: $msg")
                cleanup(success, msg, onResult)
            }
        })
    }

    private fun cleanup(success: Boolean, message: String, onResult: ((Boolean, String) -> Unit)?) {
        Handler(Looper.getMainLooper()).post {
            destroyHeadlessWebView()
            isRefreshing = false
            onResult?.invoke(success, message)
        }
    }

    private fun destroyHeadlessWebView() {
        try {
            timeoutHandler?.removeCallbacksAndMessages(null)
            timeoutHandler = null
            checkCookieRunnable = null

            headlessWebView?.let {
                it.stopLoading()
                it.clearHistory()
                it.destroy()
            }
            headlessWebView = null
        } catch (e: Exception) {
            Log.e(TAG, "Error saat membersihkan Headless WebView: ${e.message}")
        }
    }

    /**
     * Notifikasi "Token GoPay mati" saat silent refresh gagal karena sesi
     * GoBiz kedaluwarsa (jalur timeout). Ketuk notifikasi membuka halaman
     * login GoBiz; email terisi otomatis di sana, tetapi pengguna memilih
     * sendiri login pakai password atau OTP dan menekan Masuk sendiri —
     * aplikasi TIDAK menyimpan/mengisi password dan TIDAK membaca OTP.
     *
     * Anti-spam: maksimal satu notifikasi per 6 jam (penanda
     * KEY_LAST_TOKEN_DEAD_NOTIF_TIME); penanda direset saat refresh/login
     * sukses berikutnya, jadi episode kegagalan baru tetap diberitahukan.
     * Bila izin POST_NOTIFICATIONS ditolak, tidak crash dan penanda tidak
     * ditulis — status di layar utama tetap menjadi penanda.
     */
    fun notifyTokenDead(context: Context) {
        try {
            val sharedPref = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
            val now = System.currentTimeMillis()
            val lastNotif = sharedPref.getLong(KEY_LAST_TOKEN_DEAD_NOTIF_TIME, 0L)
            if (now - lastNotif < NOTIF_ANTI_SPAM_MS) {
                Log.d(TAG, "Notifikasi token mati dilewati (anti-spam, terakhir < 6 jam lalu).")
                return
            }
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
                ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
            ) {
                Log.d(TAG, "Notifikasi token mati dilewati: izin notifikasi belum diberikan.")
                return
            }

            val notificationManager =
                context.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                val channel = NotificationChannel(
                    TOKEN_DEAD_CHANNEL_ID,
                    context.getString(R.string.notif_token_channel_name),
                    NotificationManager.IMPORTANCE_DEFAULT
                )
                notificationManager.createNotificationChannel(channel)
            }

            val loginIntent = Intent(context, GobizLoginActivity::class.java).apply {
                flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP
            }
            val pendingIntent = PendingIntent.getActivity(
                context,
                TOKEN_DEAD_NOTIFICATION_ID,
                loginIntent,
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
            )

            val notification = NotificationCompat.Builder(context, TOKEN_DEAD_CHANNEL_ID)
                .setContentTitle(context.getString(R.string.notif_token_dead_title))
                .setContentText(context.getString(R.string.notif_token_dead_text))
                .setStyle(NotificationCompat.BigTextStyle().bigText(context.getString(R.string.notif_token_dead_text)))
                .setSmallIcon(R.mipmap.ic_launcher)
                .setContentIntent(pendingIntent)
                .setAutoCancel(true)
                .build()

            notificationManager.notify(TOKEN_DEAD_NOTIFICATION_ID, notification)
            sharedPref.edit().putLong(KEY_LAST_TOKEN_DEAD_NOTIF_TIME, now).apply()
        } catch (e: Exception) {
            // Notifikasi gagal tidak boleh mengganggu alur refresh.
            Log.e(TAG, "Gagal menampilkan notifikasi token mati: ${e.message}")
        }
    }

    /** Hapus notifikasi token mati (sesudah refresh/login sukses). */
    fun cancelTokenDeadNotification(context: Context) {
        try {
            val notificationManager =
                context.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
            notificationManager.cancel(TOKEN_DEAD_NOTIFICATION_ID)
        } catch (_: Exception) {
            // Abaikan: notifikasi mungkin sudah tidak ada.
        }
    }

    /**
     * Jadwalkan pemeriksaan berkala pengingat refresh token.
     *
     * Alarm TIDAK eksak per jam (setInexactRepeating): tidak meminta izin
     * exact-alarm, dan sistem boleh menggesernya demi hemat baterai — cukup
     * untuk jaring pengaman, bukan jam presisi. Dipanggil saat aplikasi
     * dibuka (MainActivity) dan saat boot (BootReceiver); idempoten karena
     * PendingIntent yang sama dipakai ulang.
     *
     * Batas jujur: aplikasi yang di-force-stop, atau penghemat baterai
     * agresif di sebagian HP, tetap bisa menahan/menghapus alarm ini.
     * Pengecualian baterai untuk aplikasi tetap dianjurkan.
     */
    fun scheduleRefreshReminderCheck(context: Context) {
        try {
            val alarmManager = context.getSystemService(Context.ALARM_SERVICE) as AlarmManager
            val intent = Intent(context, RefreshReminderReceiver::class.java)
            val pendingIntent = PendingIntent.getBroadcast(
                context,
                REFRESH_REMINDER_NOTIFICATION_ID,
                intent,
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
            )
            alarmManager.setInexactRepeating(
                AlarmManager.ELAPSED_REALTIME_WAKEUP,
                SystemClock.elapsedRealtime() + AlarmManager.INTERVAL_HOUR,
                AlarmManager.INTERVAL_HOUR,
                pendingIntent
            )
        } catch (e: Exception) {
            // Penjadwalan gagal tidak boleh mengganggu alur aplikasi.
            Log.e(TAG, "Gagal menjadwalkan pemeriksaan pengingat refresh: ${e.message}")
        }
    }

    /**
     * Periksa umur refresh sukses terakhir; bila sudah lewat jadwal secara
     * berarti (> 7 jam), tampilkan notifikasi pengingat membuka aplikasi.
     * Membuka aplikasi memicu silent refresh TANPA login selama sesi GoBiz
     * masih hidup — pengingat ini untuk kasus aplikasi tidak hidup (mis.
     * dimatikan penghemat baterai) sehingga refresh diam tidak berjalan.
     *
     * Anti-spam: maksimal satu pengingat per 6 jam; penanda direset dan
     * notifikasi dibersihkan sesudah refresh sukses berikutnya. Belum pernah
     * login GoBiz / belum pernah refresh sukses: tidak mengingatkan (itu
     * wilayah notifikasi token mati + layar utama). Izin POST_NOTIFICATIONS
     * ditolak: tidak crash, penanda tidak ditulis.
     */
    fun checkRefreshReminder(context: Context) {
        try {
            val sharedPref = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
            val lastRefreshTime = sharedPref.getLong(KEY_LAST_REFRESH_TIME, 0L)
            if (lastRefreshTime == 0L) {
                return
            }
            val now = System.currentTimeMillis()
            if (now - lastRefreshTime < REFRESH_REMINDER_THRESHOLD_MS) {
                return
            }
            val lastReminder = sharedPref.getLong(KEY_LAST_REFRESH_REMINDER_NOTIF_TIME, 0L)
            if (now - lastReminder < NOTIF_ANTI_SPAM_MS) {
                Log.d(TAG, "Pengingat refresh dilewati (anti-spam, terakhir < 6 jam lalu).")
                return
            }
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
                ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
            ) {
                Log.d(TAG, "Pengingat refresh dilewati: izin notifikasi belum diberikan.")
                return
            }

            val notificationManager =
                context.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                val channel = NotificationChannel(
                    TOKEN_DEAD_CHANNEL_ID,
                    context.getString(R.string.notif_token_channel_name),
                    NotificationManager.IMPORTANCE_DEFAULT
                )
                notificationManager.createNotificationChannel(channel)
            }

            val openIntent = Intent(context, MainActivity::class.java).apply {
                flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP
            }
            val pendingIntent = PendingIntent.getActivity(
                context,
                REFRESH_REMINDER_NOTIFICATION_ID,
                openIntent,
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
            )

            val notification = NotificationCompat.Builder(context, TOKEN_DEAD_CHANNEL_ID)
                .setContentTitle(context.getString(R.string.notif_refresh_reminder_title))
                .setContentText(context.getString(R.string.notif_refresh_reminder_text))
                .setStyle(NotificationCompat.BigTextStyle().bigText(context.getString(R.string.notif_refresh_reminder_text)))
                .setSmallIcon(R.mipmap.ic_launcher)
                .setContentIntent(pendingIntent)
                .setAutoCancel(true)
                .build()

            notificationManager.notify(REFRESH_REMINDER_NOTIFICATION_ID, notification)
            sharedPref.edit().putLong(KEY_LAST_REFRESH_REMINDER_NOTIF_TIME, now).apply()
        } catch (e: Exception) {
            Log.e(TAG, "Gagal menampilkan pengingat refresh token: ${e.message}")
        }
    }

    /** Hapus notifikasi pengingat refresh (sesudah refresh sukses). */
    fun cancelRefreshReminderNotification(context: Context) {
        try {
            val notificationManager =
                context.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
            notificationManager.cancel(REFRESH_REMINDER_NOTIFICATION_ID)
        } catch (_: Exception) {
            // Abaikan: notifikasi mungkin sudah tidak ada.
        }
    }

    /** true bila URL akhir adalah halaman login GoBiz (sesi mati sungguhan). */
    private fun isLoginUrl(url: String?): Boolean {
        if (url.isNullOrEmpty()) return false
        val path = try {
            java.net.URI(url).path?.lowercase() ?: return false
        } catch (_: Exception) {
            return false
        }
        return path.contains("login")
    }

    /**
     * Catat satu kegagalan silent refresh (timeout) dan status jujurnya.
     * Mengembalikan jumlah kegagalan berturut-turut; sukses refresh/login
     * manual mereset hitungan. Sebab dibedakan di teks status: sesi mati
     * (redirect login) vs portal lambat/offline (tetap di portal).
     */
    private fun recordRefreshFailure(context: Context, sessionDead: Boolean): Int {
        val sharedPref = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
        val failCount = sharedPref.getInt(KEY_REFRESH_FAIL_COUNT, 0) + 1
        val status = if (sessionDead) {
            "Gagal: Sesi GoBiz kedaluwarsa — login ulang agar token bisa diperbarui. (gagal beruntun ke-$failCount)"
        } else {
            "Gagal: Portal GoBiz lambat/offline — dicoba lagi pada pemeriksaan berikutnya. (gagal beruntun ke-$failCount)"
        }
        with(sharedPref.edit()) {
            putInt(KEY_REFRESH_FAIL_COUNT, failCount)
            putLong(KEY_LAST_FAIL_TIME, System.currentTimeMillis())
            putString(KEY_LAST_REFRESH_STATUS, status)
            apply()
        }
        return failCount
    }

    /** Simpan diagnostik percobaan terakhir TANPA nilai token. */
    private fun saveDiag(context: Context, urlCategory: String, tokenState: String, refreshPresent: Boolean) {
        with(context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE).edit()) {
            putString(KEY_DIAG_URL_CATEGORY, urlCategory)
            putString(KEY_DIAG_TOKEN_STATE, tokenState)
            putBoolean(KEY_DIAG_REFRESH_PRESENT, refreshPresent)
            apply()
        }
    }

    private fun saveRefreshStatus(context: Context, status: String) {
        val sharedPref = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
        sharedPref.edit().putString(KEY_LAST_REFRESH_STATUS, status).apply()
    }

    /**
     * Mengekstrak access_token dan refresh_token dari CookieManager maupun WebStorage (localStorage/sessionStorage).
     */
    fun extractTokensFromWebView(
        webView: WebView,
        cookieManager: CookieManager,
        onExtracted: (String, String) -> Unit
    ) {
        // H-04: ekstraksi token HANYA bila URL aktif adalah domain GoBiz.
        if (!isGobizHost(webView.url)) {
            onExtracted("", "")
            return
        }
        val cookies = listOfNotNull(
            cookieManager.getCookie(GOBIZ_PORTAL_URL),
            cookieManager.getCookie("https://app.gobiz.co.id")
        ).joinToString("; ")

        var cookieAccess = ""
        var cookieRefresh = ""

        val accessMatcher = Pattern.compile("access_token=([^;]+)").matcher(cookies)
        if (accessMatcher.find()) {
            cookieAccess = accessMatcher.group(1)?.trim() ?: ""
        }
        val refreshMatcher = Pattern.compile("refresh_token=([^;]+)").matcher(cookies)
        if (refreshMatcher.find()) {
            cookieRefresh = refreshMatcher.group(1)?.trim() ?: ""
        }

        val js = """
            (function() {
                var access = '', refresh = '';
                try {
                    var stores = [window.localStorage, window.sessionStorage];
                    for (var s = 0; s < stores.length; s++) {
                        var st = stores[s];
                        if (!st) continue;
                        for (var i = 0; i < st.length; i++) {
                            var k = st.key(i) || '';
                            var v = st.getItem(k) || '';
                            if ((k === 'access_token' || k === 'token' || k === 'auth_token') && v.length > 20 && v.charAt(0) !== '{') {
                                access = access || v.replace(/^"|"$/g, '');
                            }
                            if (k === 'refresh_token' && v.length > 15 && v.charAt(0) !== '{') {
                                refresh = refresh || v.replace(/^"|"$/g, '');
                            }
                            if (v.indexOf('access_token') !== -1 || v.indexOf('refresh_token') !== -1) {
                                var mA = v.match(/"access_token"\s*:\s*"([^"]+)"/);
                                if (mA && mA[1]) access = access || mA[1];
                                var mR = v.match(/"refresh_token"\s*:\s*"([^"]+)"/);
                                if (mR && mR[1]) refresh = refresh || mR[1];
                            }
                        }
                    }
                } catch (e) {}
                return JSON.stringify({access_token: access, refresh_token: refresh});
            })()
        """.trimIndent()

        try {
            webView.evaluateJavascript(js) { rawResult ->
                var storageAccess = ""
                var storageRefresh = ""
                if (!rawResult.isNullOrEmpty() && rawResult != "null") {
                    try {
                        val unquoted = if (rawResult.startsWith("\"") && rawResult.endsWith("\"")) {
                            org.json.JSONTokener(rawResult).nextValue().toString()
                        } else {
                            rawResult
                        }
                        val obj = JSONObject(unquoted)
                        storageAccess = obj.optString("access_token", "").trim()
                        storageRefresh = obj.optString("refresh_token", "").trim()
                    } catch (_: Exception) {}
                }
                val finalAccess = if (cookieAccess.length > 20) cookieAccess else storageAccess
                val finalRefresh = if (cookieRefresh.length > 15) cookieRefresh else storageRefresh
                onExtracted(finalAccess, finalRefresh)
            }
        } catch (_: Exception) {
            onExtracted(cookieAccess, cookieRefresh)
        }
    }

    fun resolveApiUrl(webhookUrl: String, action: String = "update_gopay_token"): String {
        val trimmed = webhookUrl.trim()
        val base = when {
            trimmed.contains("qris_verify.php") -> trimmed.replace("qris_verify.php", "api.php")
            trimmed.endsWith("/") -> "${trimmed}api.php"
            else -> {
                val lastSlash = trimmed.lastIndexOf('/')
                if (lastSlash != -1 && trimmed.substring(lastSlash).contains(".php")) {
                    "${trimmed.substring(0, lastSlash)}/api.php"
                } else {
                    "$trimmed/api.php"
                }
            }
        }
        return if (base.contains("?")) "$base&action=$action" else "$base?action=$action"
    }
}
