package com.mikhpay.forwarder

import android.content.Context
import android.content.Intent
import android.graphics.Bitmap
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.os.VibrationEffect
import android.os.Vibrator
import android.os.VibratorManager
import android.view.MotionEvent
import android.view.View
import android.webkit.*
import android.widget.Button
import android.widget.ImageButton
import android.widget.ProgressBar
import android.widget.TextView
import android.widget.Toast
import androidx.appcompat.app.AlertDialog
import androidx.appcompat.app.AppCompatActivity
import okhttp3.*
import okhttp3.MediaType.Companion.toMediaTypeOrNull
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONObject
import java.io.IOException
import java.util.regex.Pattern

class GobizLoginActivity : AppCompatActivity() {

    private lateinit var webView: WebView
    private lateinit var webProgress: ProgressBar
    private lateinit var btnBack: ImageButton
    private lateinit var btnRefresh: Button
    private lateinit var syncOverlay: View
    private lateinit var syncStatusText: TextView
    private lateinit var currentUrlText: TextView

    private val cookieHandler = Handler(Looper.getMainLooper())
    private var isSyncing = false
    private var isTokenDetected = false
    // Pre-fill email cukup sekali per layar login; sesudah terisi (atau
    // pengguna mengosongkannya sendiri) aplikasi tidak mengisi ulang.
    private var isEmailPrefilled = false

    private val targetUrl = GobizTokenManager.GOBIZ_PORTAL_URL

    // Periodic cookie checker for Single Page App (SPA) token changes
    private val cookieCheckRunnable = object : Runnable {
        override fun run() {
            if (!isTokenDetected && !isSyncing) {
                checkCookiesForToken()
                // SPA GoBiz: kolom email bisa baru muncul sesudah pengguna
                // memilih login email, jadi pre-fill dicoba berkala sampai
                // berhasil sekali (penjagaan domain di dalam fungsinya).
                prefillGobizEmail()
                cookieHandler.postDelayed(this, 1500)
            }
        }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        MainActivity.applySavedTheme(this)
        super.onCreate(savedInstanceState)
        setContentView(R.layout.activity_gobiz_login)

        webView = findViewById(R.id.web_view)
        webProgress = findViewById(R.id.web_progress)
        btnBack = findViewById(R.id.btn_back)
        btnRefresh = findViewById(R.id.btn_refresh)
        syncOverlay = findViewById(R.id.sync_overlay)
        syncStatusText = findViewById(R.id.sync_status_text)
        currentUrlText = findViewById(R.id.current_url_text)

        btnBack.setOnClickListener {
            finish()
        }

        btnRefresh.setOnClickListener {
            webView.reload()
        }

        setupWebView()
        webView.loadUrl(targetUrl)

        // Start periodic cookie watcher
        cookieHandler.postDelayed(cookieCheckRunnable, 2000)
    }

    override fun onDestroy() {
        super.onDestroy()
        cookieHandler.removeCallbacks(cookieCheckRunnable)
        webView.stopLoading()
    }

    private fun setupWebView() {
        // Fix focusability so soft keyboard doesn't dismiss when tapping inputs
        webView.isFocusable = true
        webView.isFocusableInTouchMode = true
        webView.requestFocus(View.FOCUS_DOWN)
        webView.setOnTouchListener { v, event ->
            when (event.action) {
                MotionEvent.ACTION_DOWN, MotionEvent.ACTION_UP -> {
                    if (!v.hasFocus()) {
                        v.requestFocus()
                    }
                }
            }
            false
        }

        val settings = webView.settings
        settings.javaScriptEnabled = true
        settings.domStorageEnabled = true
        settings.databaseEnabled = true
        settings.useWideViewPort = true
        settings.loadWithOverviewMode = true
        settings.setSupportZoom(true)
        settings.builtInZoomControls = true
        settings.displayZoomControls = false
        settings.mixedContentMode = WebSettings.MIXED_CONTENT_NEVER_ALLOW
        // Use shared User-Agent with GobizTokenManager so session cookies/storage remain consistent
        settings.userAgentString = GobizTokenManager.GOBIZ_USER_AGENT

        val cookieManager = CookieManager.getInstance()
        cookieManager.setAcceptCookie(true)
        // H-04: matikan third-party cookies — sesi login GoBiz adalah first-party.
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.LOLLIPOP) {
            cookieManager.setAcceptThirdPartyCookies(webView, false)
        }
        // JANGAN hapus access_token saat layar login dibuka: menghapusnya
        // sebelum token pengganti terbukti ada me-logout sesi yang masih
        // hidup (Sync Ulang langsung mendarat di halaman login). Token
        // lama tidak akan terkirim ulang karena penangkapan mensyaratkan
        // token != token lama; login ulang sungguhan mencetak token baru.

        webView.webChromeClient = object : WebChromeClient() {
            override fun onProgressChanged(view: WebView?, newProgress: Int) {
                webProgress.progress = newProgress
                if (newProgress >= 100) {
                    webProgress.visibility = View.GONE
                } else {
                    webProgress.visibility = View.VISIBLE
                }
            }
        }

        webView.webViewClient = object : WebViewClient() {
            // H-04: allowlist domain GoBiz — navigasi ke luar daftar dibuka di
            // browser eksternal, TIDAK di dalam WebView login ini. Tidak ada
            // onReceivedSslError di sini: default WebView membatalkan sertifikat
            // tidak valid, dan override handler.proceed() DILARANG.
            override fun shouldOverrideUrlLoading(view: WebView?, request: WebResourceRequest?): Boolean {
                val url = request?.url?.toString() ?: return false
                return shouldOpenExternally(url)
            }

            @Suppress("DEPRECATION")
            override fun shouldOverrideUrlLoading(view: WebView?, url: String?): Boolean {
                return shouldOpenExternally(url)
            }

            override fun onPageStarted(view: WebView?, url: String?, favicon: Bitmap?) {
                super.onPageStarted(view, url, favicon)
                updateCurrentUrl(url)
                checkCookiesForToken()
            }

            override fun onPageFinished(view: WebView?, url: String?) {
                super.onPageFinished(view, url)
                updateCurrentUrl(url)
                checkCookiesForToken()
                prefillGobizEmail()
            }
        }
    }

    /** H-04: true bila URL di luar domain GoBiz → buka di browser eksternal. */
    private fun shouldOpenExternally(url: String?): Boolean {
        if (url.isNullOrEmpty()) return true
        if (GobizTokenManager.isGobizHost(url)) return false
        try {
            startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(url)))
        } catch (_: Exception) {
            Toast.makeText(this, "Alamat di luar GoBiz diblokir di layar login ini.", Toast.LENGTH_LONG).show()
        }
        return true
    }

    /** H-04: tampilkan alamat aktif agar pengguna bisa memeriksa domain sebelum memasukkan OTP. */
    private fun updateCurrentUrl(url: String?) {
        if (url.isNullOrEmpty()) return
        currentUrlText.text = getString(R.string.gobiz_current_url, url.take(80))
    }

    /**
     * Isi otomatis kolom email di form login GoBiz dari pengaturan
     * "Email GoBiz" (bila pengguna mengisinya). HANYA email: password
     * TIDAK disimpan/diisi aplikasi, form TIDAK dikirim otomatis, dan OTP
     * TIDAK dibaca dari mana pun — pengguna memilih sendiri login pakai
     * password atau OTP lalu menekan Masuk sendiri.
     *
     * Penjagaan: injeksi JS hanya bila URL aktif adalah host GoBiz resmi
     * (allowlist yang sama dengan ekstraksi token, H-04). Kolom yang sudah
     * berisi tidak ditimpa. Kegagalan injeksi tidak merusak login manual.
     */
    private fun prefillGobizEmail() {
        if (isEmailPrefilled || isTokenDetected || isSyncing) return
        if (!GobizTokenManager.isGobizHost(webView.url)) return
        val email = SecurePrefs.getGobizEmail(this).trim()
        if (email.isEmpty()) return

        // JSONObject.quote meng-escape email dengan aman sebagai literal JS.
        val quotedEmail = JSONObject.quote(email)
        val js = """
            (function() {
                try {
                    var email = $quotedEmail;
                    var inputs = document.querySelectorAll('input');
                    for (var i = 0; i < inputs.length; i++) {
                        var el = inputs[i];
                        var type = (el.getAttribute('type') || '').toLowerCase();
                        if (type === 'password' || type === 'hidden' || type === 'checkbox' || type === 'radio') continue;
                        var hint = ((el.getAttribute('name') || '') + ' ' +
                            (el.getAttribute('id') || '') + ' ' +
                            (el.getAttribute('placeholder') || '') + ' ' +
                            (el.getAttribute('aria-label') || '') + ' ' +
                            (el.getAttribute('autocomplete') || '')).toLowerCase();
                        if (type !== 'email' && hint.indexOf('email') === -1) continue;
                        if (el.value && el.value.trim() !== '') return 'already';
                        var setter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value');
                        if (setter && setter.set) { setter.set.call(el, email); } else { el.value = email; }
                        el.dispatchEvent(new Event('input', { bubbles: true }));
                        el.dispatchEvent(new Event('change', { bubbles: true }));
                        return 'filled';
                    }
                    return 'notfound';
                } catch (e) { return 'error'; }
            })()
        """.trimIndent()

        try {
            webView.evaluateJavascript(js) { result ->
                // 'filled'/'already': selesai, jangan isi ulang. 'notfound'
                // (kolom email belum muncul di SPA) dicoba lagi berkala.
                if (result != null && (result.contains("filled") || result.contains("already"))) {
                    isEmailPrefilled = true
                }
            }
        } catch (_: Exception) {
            // Injeksi gagal: login manual tetap berjalan seperti biasa.
        }
    }

    /**
     * Inspect active cookies and WebStorage for GoBiz JWT access_token & refresh_token
     */
    private fun checkCookiesForToken() {
        if (isTokenDetected || isSyncing) return

        // H-04: ekstraksi token HANYA bila URL aktif adalah domain GoBiz.
        if (!GobizTokenManager.isGobizHost(webView.url)) return

        val cookieManager = CookieManager.getInstance()
        val oldToken = SecurePrefs.getLastGobizToken(this)

        GobizTokenManager.extractTokensFromWebView(webView, cookieManager) { token, refreshToken ->
            if (!isTokenDetected && !isSyncing && token.length > 20 && token != oldToken) {
                isTokenDetected = true
                cookieManager.flush()
                runOnUiThread {
                    onTokenFound(token, refreshToken)
                }
            }
        }
    }

    /**
     * Triggered when token is successfully detected from GoBiz session
     */
    private fun onTokenFound(token: String, refreshToken: String) {
        isSyncing = true
        syncOverlay.visibility = View.VISIBLE
        syncStatusText.text = "Token terdeteksi! Mengirim ke server MikhPay..."

        val sharedPref = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        val webhookUrl = sharedPref.getString("webhook_url", "") ?: ""
        // H6: upload token ke api.php?action=update_gopay_token hanya
        // menerima API key admin — bukan token webhook QRIS.
        val apiKey = SecurePrefs.getAdminApiKey(this)

        if (webhookUrl.isEmpty()) {
            syncOverlay.visibility = View.GONE
            isSyncing = false
            Toast.makeText(this, "Webhook URL belum diatur di menu utama.", Toast.LENGTH_LONG).show()
            return
        }

        if (apiKey.isEmpty()) {
            syncOverlay.visibility = View.GONE
            isSyncing = false
            Toast.makeText(this, "API Key Admin belum diisi di menu utama.", Toast.LENGTH_LONG).show()
            return
        }

        // K-03: token GoBiz tidak pernah dikirim ke host publik via http.
        when (UrlPolicy.classify(webhookUrl)) {
            UrlPolicy.Verdict.BLOCKED_PUBLIC_HTTP, UrlPolicy.Verdict.INVALID -> {
                syncOverlay.visibility = View.GONE
                isSyncing = false
                isTokenDetected = false
                AlertDialog.Builder(this)
                    .setTitle("Token Tidak Dikirim")
                    .setMessage("Webhook URL memakai http:// ke server publik — token GoBiz tidak boleh dikirim tanpa enkripsi. Ganti Webhook URL ke https:// atau IP lokal (192.168.x.x), lalu login ulang.")
                    .setPositiveButton("OK", null)
                    .show()
                return
            }
            UrlPolicy.Verdict.HTTP_PRIVATE -> {
                Toast.makeText(this, "Peringatan: token dikirim lewat http:// tanpa enkripsi (server lokal).", Toast.LENGTH_LONG).show()
            }
            UrlPolicy.Verdict.HTTPS -> {}
        }

        // Derive api.php URL from webhook_url
        val apiUrl = GobizTokenManager.resolveApiUrl(webhookUrl)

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
                runOnUiThread {
                    syncOverlay.visibility = View.GONE
                    isSyncing = false
                    isTokenDetected = false
                    AlertDialog.Builder(this@GobizLoginActivity)
                        .setTitle("Gagal Sinkronisasi")
                        .setMessage("Tidak dapat menghubungi server MikhPay. Periksa internet HP dan Alamat Server, lalu coba lagi.")
                        .setPositiveButton("Coba Lagi") { _, _ ->
                            onTokenFound(token, refreshToken)
                        }
                        .setNegativeButton("Tutup", null)
                        .show()
                }
            }

            override fun onResponse(call: Call, response: Response) {
                val respBody = response.body?.string() ?: ""
                runOnUiThread {
                    syncOverlay.visibility = View.GONE
                    if (response.isSuccessful) {
                        try {
                            val json = JSONObject(respBody)
                            val status = json.optString("status", "")
                            if (status == "success") {
                                triggerHapticSuccess()
                                val merchantName = json.optString("merchant_name", "Toko Anda")
                                val merchantId = json.optString("merchant_id", "")

                                // Update session status for background auto-refresh
                                with(sharedPref.edit()) {
                                    putLong(GobizTokenManager.KEY_LAST_REFRESH_TIME, System.currentTimeMillis())
                                    putBoolean(GobizTokenManager.KEY_GOBIZ_SESSION_ACTIVE, true)
                                    putString(GobizTokenManager.KEY_LAST_REFRESH_STATUS, "Login manual sukses")
                                    putInt(GobizTokenManager.KEY_REFRESH_FAIL_COUNT, 0)
                                    putLong(GobizTokenManager.KEY_LAST_FAIL_TIME, 0L)
                                    putLong(GobizTokenManager.KEY_LAST_ALIVE_CHECK_TIME, 0L)
                                    // Episode kegagalan selesai: reset anti-spam
                                    // notifikasi token mati.
                                    putLong(GobizTokenManager.KEY_LAST_TOKEN_DEAD_NOTIF_TIME, 0L)
                                    apply()
                                }
                                GobizTokenManager.cancelTokenDeadNotification(this@GobizLoginActivity)
                                // Token akses disimpan terenkripsi (K-01). Bila enkripsi gagal,
                                // token tidak disimpan lokal — server sudah memegang token itu.
                                SecurePrefs.putLastGobizToken(this@GobizLoginActivity, token)

                                AlertDialog.Builder(this@GobizLoginActivity)
                                    .setTitle("Sinkronisasi Berhasil!")
                                    .setMessage("Akun GoBiz terhubung dengan sukses ke server MikhPay.\n\nMerchant: $merchantName\nID: $merchantId\n\nAuto-Sync di server kini aktif.")
                                    .setCancelable(false)
                                    .setPositiveButton("Selesai") { _, _ ->
                                        finish()
                                    }
                                    .show()
                                return@runOnUiThread
                            }
                        } catch (e: Exception) {
                            // Fallback to error alert
                        }
                    }

                    isSyncing = false
                    isTokenDetected = false
                    // H-06: jangan tampilkan isi mentah respons server ke pengguna.
                    AlertDialog.Builder(this@GobizLoginActivity)
                        .setTitle("Respon Server")
                        .setMessage("Server menolak sinkronisasi (kode ${response.code}). Periksa API Key Admin dan Alamat Server, lalu coba lagi.")
                        .setPositiveButton("OK", null)
                        .show()
                }
            }
        })
    }

    /**
     * Vibrate on success
     */
    private fun triggerHapticSuccess() {
        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
                val vibratorManager = getSystemService(Context.VIBRATOR_MANAGER_SERVICE) as VibratorManager
                val vibrator = vibratorManager.defaultVibrator
                vibrator.vibrate(VibrationEffect.createPredefined(VibrationEffect.EFFECT_CLICK))
            } else {
                @Suppress("DEPRECATION")
                val vibrator = getSystemService(Context.VIBRATOR_SERVICE) as Vibrator
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                    vibrator.vibrate(VibrationEffect.createOneShot(150, VibrationEffect.DEFAULT_AMPLITUDE))
                } else {
                    @Suppress("DEPRECATION")
                    vibrator.vibrate(150)
                }
            }
        } catch (e: Exception) {
            // Ignore haptic errors on unsupported devices
        }
    }
}
