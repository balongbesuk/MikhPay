package com.mikhpay.forwarder

import android.Manifest
import android.content.ClipData
import android.content.ClipboardManager
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.Color
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.view.View
import android.widget.Button
import android.widget.EditText
import android.widget.ImageView
import android.widget.PopupMenu
import android.widget.RadioGroup
import android.widget.TextView
import android.widget.Toast
import androidx.appcompat.app.AlertDialog
import androidx.appcompat.app.AppCompatActivity
import androidx.appcompat.app.AppCompatDelegate
import androidx.core.app.ActivityCompat
import androidx.core.content.ContextCompat
import okhttp3.*
import okhttp3.MediaType.Companion.toMediaTypeOrNull
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONObject
import java.io.IOException
import java.text.SimpleDateFormat
import java.util.Calendar
import java.util.Date
import java.util.Locale

class MainActivity : AppCompatActivity() {

    private lateinit var statusDot: View
    private lateinit var statusText: TextView
    private lateinit var btnGrantPermission: Button
    private lateinit var batteryStatusDot: View
    private lateinit var batteryStatusText: TextView
    private lateinit var btnIgnoreBattery: Button
    private lateinit var inputWebhookUrl: EditText
    private lateinit var inputApiKey: EditText
    private lateinit var inputAdminApiKey: EditText
    private lateinit var inputGobizEmail: EditText
    private lateinit var inputCustomRegex: EditText
    private lateinit var inputPackageWhitelist: EditText
    private lateinit var btnSave: Button
    private lateinit var btnTest: Button
    private lateinit var btnTestRegex: Button
    private lateinit var btnSimulateNotif: Button
    private lateinit var btnClearLogs: Button
    private lateinit var logsContainer: android.widget.LinearLayout
    private lateinit var queueStatusText: TextView
    private lateinit var btnGobizLogin: Button
    private lateinit var gopayStatusDot: View
    private lateinit var gopayStatusText: TextView
    private lateinit var btnQuickSyncToken: Button
    private lateinit var lastActiveText: TextView
    private lateinit var restartHintText: TextView
    private var cardNotifGuide: View? = null
    private lateinit var btnOpenAppSettings: Button
    private lateinit var btnRequestNotifPermission: Button

    // Rombak tampilan empat tab + wizard: keadaan ringkasan Beranda.
    private var gopayActive = false
    private var gopayChecked = false

    /** Keadaan token untuk border kartu: aktif / kedaluwarsa-mati / belum terhubung. */
    private enum class TokenCardState { ACTIVE, EXPIRED, NOT_CONNECTED }
    private var tokenCardState = TokenCardState.NOT_CONNECTED
    private var wizardStep = 1
    private var currentTabId = R.id.tab_beranda

    companion object {
        private const val REQUEST_POST_NOTIFICATIONS = 101
        private const val KEY_NOTIF_PERMISSION_ASKED = "notif_permission_asked"
        private const val KEY_WIZARD_DISMISSED = "wizard_dismissed"
        private const val KEY_THEME_MODE = "theme_mode"
        private const val KEY_CURRENT_TAB = "current_tab"

        /** Terapkan pilihan tema tersimpan (bawaan: ikuti sistem). */
        fun applySavedTheme(context: Context) {
            val mode = when (context.getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
                .getString(KEY_THEME_MODE, "system")) {
                "light" -> AppCompatDelegate.MODE_NIGHT_NO
                "dark" -> AppCompatDelegate.MODE_NIGHT_YES
                else -> AppCompatDelegate.MODE_NIGHT_FOLLOW_SYSTEM
            }
            if (AppCompatDelegate.getDefaultNightMode() != mode) {
                AppCompatDelegate.setDefaultNightMode(mode)
            }
        }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        applySavedTheme(this)
        super.onCreate(savedInstanceState);
        setContentView(R.layout.activity_main);

        // Bind Views
        try {
            val verName = packageManager.getPackageInfo(packageName, 0).versionName ?: "3.2"
            findViewById<TextView>(R.id.app_title)?.text = "MikhPay v$verName"
        } catch (_: Exception) {}
        statusDot = findViewById(R.id.status_dot)
        statusText = findViewById(R.id.status_text)
        btnGrantPermission = findViewById(R.id.btn_grant_permission)
        inputWebhookUrl = findViewById(R.id.input_webhook_url)
        inputApiKey = findViewById(R.id.input_api_key)
        inputAdminApiKey = findViewById(R.id.input_admin_api_key)
        inputGobizEmail = findViewById(R.id.input_gobiz_email)
        inputPackageWhitelist = findViewById(R.id.input_package_whitelist)
        btnSave = findViewById(R.id.btn_save)
        btnTest = findViewById(R.id.btn_test)
        btnTestRegex = findViewById(R.id.btn_test_regex)
        batteryStatusDot = findViewById(R.id.battery_status_dot)
        batteryStatusText = findViewById(R.id.battery_status_text)
        btnIgnoreBattery = findViewById(R.id.btn_ignore_battery)
        inputCustomRegex = findViewById(R.id.input_custom_regex)
        logsContainer = findViewById(R.id.logs_container)
        queueStatusText = findViewById(R.id.queue_status_text)
        btnSimulateNotif = findViewById(R.id.btn_simulate_notif)
        btnClearLogs = findViewById(R.id.btn_clear_logs)
        btnGobizLogin = findViewById(R.id.btn_gobiz_login)
        gopayStatusDot = findViewById(R.id.gopay_status_dot)
        gopayStatusText = findViewById(R.id.gopay_status_text)
        btnQuickSyncToken = findViewById(R.id.btn_quick_sync_token)
        lastActiveText = findViewById(R.id.last_active_text)
        restartHintText = findViewById(R.id.restart_hint_text)
        cardNotifGuide = findViewById(R.id.card_notif_permission_guide)
        btnOpenAppSettings = findViewById(R.id.btn_open_app_settings)
        btnRequestNotifPermission = findViewById(R.id.btn_request_notif_permission)

        btnQuickSyncToken.setOnClickListener {
            // Sync Ulang = paksa silent refresh sekarang (melewati interval
            // 2 jam + jeda antar-kegagalan), BUKAN membuka layar login —
            // membuka login tidak boleh me-logout sesi yang masih hidup.
            Toast.makeText(this, "Menyinkronkan token GoBiz...", Toast.LENGTH_SHORT).show()
            GobizTokenManager.checkAndSilentRefresh(this, force = true) { _, msg ->
                runOnUiThread {
                    Toast.makeText(this, msg, Toast.LENGTH_LONG).show()
                    checkGopayTokenStatus()
                }
            }
        }

        btnOpenAppSettings.setOnClickListener {
            openAppSettings()
        }

        btnRequestNotifPermission.setOnClickListener {
            ActivityCompat.requestPermissions(this, arrayOf(Manifest.permission.POST_NOTIFICATIONS), REQUEST_POST_NOTIFICATIONS)
        }

        // K-01: pindahkan kredensial lama dari plaintext ke penyimpanan terenkripsi.
        SecurePrefs.migrateIfNeeded(this)
        if (SecurePrefs.isEncryptionFailed() && SecurePrefs.hasLegacyCredentials(this)) {
            Toast.makeText(this, getString(R.string.encrypt_failed), Toast.LENGTH_LONG).show()
        }

        // K2: izin POST_NOTIFICATIONS — jelaskan dulu (dialog), minta sekali saja.
        maybeRequestNotificationPermission()

        // Load Saved Configuration
        val sharedPref = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        val savedUrl = sharedPref.getString("webhook_url", "")
        val savedKey = SecurePrefs.getApiKey(this)
        // Kolom kedua mulai kosong pada instalasi lama: nilai lama tetap di
        // kolom pertama (token webhook) dan tidak disalin/ditimpa ke sini.
        val savedAdminKey = SecurePrefs.getAdminApiKey(this)
        // Email GoBiz (opsional): hanya untuk pre-fill kolom email di
        // halaman login GoBiz. Password tidak pernah disimpan aplikasi.
        val savedGobizEmail = SecurePrefs.getGobizEmail(this)
        val savedRegex = sharedPref.getString("custom_regex", "")
        // Default whitelist with standard payment and banking apps for user convenience
        val defaultWhitelist = "com.gojek.gopaymerchant, com.sg.gobiz, id.dana, ovo.id, com.shopee.partner, id.co.bca.mobile, mobi.winpay.merchant, com.mikhpay.forwarder"
        val savedWhitelist = sharedPref.getString("package_whitelist", defaultWhitelist)

        inputWebhookUrl.setText(savedUrl)
        inputApiKey.setText(savedKey)
        inputAdminApiKey.setText(savedAdminKey)
        inputGobizEmail.setText(savedGobizEmail)
        inputCustomRegex.setText(savedRegex)
        inputPackageWhitelist.setText(savedWhitelist)

        // Tombol Simpan Pengaturan
        btnSave.setOnClickListener {
            val url = inputWebhookUrl.text.toString().trim()
            val key = inputApiKey.text.toString().trim()
            val adminKey = inputAdminApiKey.text.toString().trim()
            val gobizEmail = inputGobizEmail.text.toString().trim()
            val regex = inputCustomRegex.text.toString().trim()
            val whitelist = inputPackageWhitelist.text.toString().trim()

            // H2: validasi saat simpan — URL harus http(s):// + host.
            if (url.isEmpty()) {
                inputWebhookUrl.error = getString(R.string.err_url_empty)
                return@setOnClickListener
            }

            // K-03: tolak http ke host publik & URL tidak valid; http privat hanya
            // dengan peringatan eksplisit.
            when (UrlPolicy.classify(url)) {
                UrlPolicy.Verdict.INVALID -> {
                    inputWebhookUrl.error = getString(R.string.err_url_invalid)
                    return@setOnClickListener
                }
                UrlPolicy.Verdict.BLOCKED_PUBLIC_HTTP -> {
                    inputWebhookUrl.error = getString(R.string.err_url_public_http)
                    return@setOnClickListener
                }
                UrlPolicy.Verdict.HTTP_PRIVATE -> {
                    Toast.makeText(this, getString(R.string.warn_http_private), Toast.LENGTH_LONG).show()
                }
                UrlPolicy.Verdict.HTTPS -> {}
            }

            // H2: uji kompilasi regex saat simpan — pola rusak tidak boleh lolos diam-diam.
            if (regex.isNotEmpty()) {
                try {
                    Regex(regex)
                } catch (e: Exception) {
                    inputCustomRegex.error = getString(R.string.err_regex_invalid, e.message ?: "")
                    return@setOnClickListener
                }
            }

            // Email GoBiz opsional: kosong boleh, tetapi bila diisi formatnya
            // harus masuk akal agar pre-fill login tidak mengisi alamat salah.
            if (gobizEmail.isNotEmpty() &&
                !android.util.Patterns.EMAIL_ADDRESS.matcher(gobizEmail).matches()
            ) {
                inputGobizEmail.error = getString(R.string.err_email_invalid)
                return@setOnClickListener
            }

            // H2: tolak whitelist kosong dengan pesan jelas.
            if (whitelist.isEmpty()) {
                inputPackageWhitelist.error = getString(R.string.err_whitelist_empty)
                return@setOnClickListener
            }

            // H2: peringatkan bila salah satu kunci kosong (peringatan, bukan
            // penolakan — pengguna mungkin baru mau mengisi setelah menyimpan
            // URL). Sejak H6 kedua kolom memang harus berisi kunci berbeda:
            // kolom pertama token webhook, kolom kedua API key admin.
            if (key.isEmpty()) {
                inputApiKey.error = getString(R.string.warn_api_key_empty)
                Toast.makeText(this, getString(R.string.warn_api_key_empty), Toast.LENGTH_LONG).show()
            }
            if (adminKey.isEmpty()) {
                inputAdminApiKey.error = getString(R.string.warn_admin_api_key_empty)
                Toast.makeText(this, getString(R.string.warn_admin_api_key_empty), Toast.LENGTH_LONG).show()
            }

            with(sharedPref.edit()) {
                putString("webhook_url", url)
                putString("custom_regex", regex)
                putString("package_whitelist", whitelist)
                apply()
            }
            // K-01: kedua kunci hanya ke penyimpanan terenkripsi — tidak
            // pernah ke plaintext.
            val keySaved = SecurePrefs.putApiKey(this, key)
            val adminKeySaved = SecurePrefs.putAdminApiKey(this, adminKey)
            // Email GoBiz ikut penyimpanan terenkripsi yang sama (data
            // pribadi); password GoBiz tidak pernah disimpan.
            val emailSaved = SecurePrefs.putGobizEmail(this, gobizEmail)
            if (keySaved && adminKeySaved && emailSaved) {
                Toast.makeText(this, getString(R.string.settings_saved), Toast.LENGTH_SHORT).show()
            } else {
                Toast.makeText(this, getString(R.string.settings_saved_key_failed), Toast.LENGTH_LONG).show()
            }
        }

        // H2: tombol "Uji Pola" — coba regex pada contoh teks sebelum disimpan.
        btnTestRegex.setOnClickListener {
            testRegex()
        }

        // Grant Permission Trigger
        btnGrantPermission.setOnClickListener {
            startActivity(Intent("android.settings.ACTION_NOTIFICATION_LISTENER_SETTINGS"))
        }

        // Ignore Battery Optimization Trigger
        btnIgnoreBattery.setOnClickListener {
            try {
                val intent = Intent().apply {
                    action = Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS
                    data = android.net.Uri.parse("package:$packageName")
                }
                startActivity(intent)
            } catch (e: Exception) {
                try {
                    val intent = Intent(Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS)
                    startActivity(intent)
                } catch (ex: Exception) {
                    Toast.makeText(this, getString(R.string.battery_manual), Toast.LENGTH_LONG).show()
                }
            }
        }

        // Test Webhook Trigger
        btnTest.setOnClickListener {
            val url = inputWebhookUrl.text.toString().trim()
            // Token webhook yang diketik (belum tentu tersimpan) — tes ini ke
            // endpoint webhook QRIS, jadi tetap kolom pertama, bukan API key
            // admin. Hanya dipakai sekali dan tidak ditulis ke mana pun;
            // penyimpanan tetap lewat SecurePrefs saat Save.
            val key = inputApiKey.text.toString().trim()
            if (url.isEmpty()) {
                inputWebhookUrl.error = getString(R.string.err_url_empty_test)
                return@setOnClickListener
            }
            if (!UrlPolicy.isAllowed(url)) {
                inputWebhookUrl.error = getString(R.string.err_url_blocked_test)
                return@setOnClickListener
            }
            // K1: tes mengirim angka PALSU ke endpoint produksi — minta konfirmasi jujur dulu.
            AlertDialog.Builder(this)
                .setTitle(getString(R.string.test_title))
                .setMessage(getString(R.string.test_message))
                .setPositiveButton(getString(R.string.test_send)) { _, _ ->
                    testWebhookConnection(url, key)
                }
                .setNegativeButton(getString(R.string.test_cancel), null)
                .show()
        }

        // Simulate Notification Trigger
        btnSimulateNotif.setOnClickListener {
            // K2: bila izin notifikasi ditolak, tampilkan kartu panduan — bukan diam.
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
                ContextCompat.checkSelfPermission(this, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
            ) {
                cardNotifGuide?.visibility = View.VISIBLE
                Toast.makeText(this, getString(R.string.sim_no_permission), Toast.LENGTH_LONG).show()
                return@setOnClickListener
            }
            // K1: konfirmasi dulu — ini hanya tes, tidak ada uang yang berpindah.
            AlertDialog.Builder(this)
                .setTitle(getString(R.string.sim_title))
                .setMessage(getString(R.string.sim_message))
                .setPositiveButton(getString(R.string.sim_continue)) { _, _ ->
                    simulateTestNotification()
                }
                .setNegativeButton(getString(R.string.test_cancel), null)
                .show()
        }

        // H3: hapus riwayat HANYA setelah dialog konfirmasi — log adalah jejak audit.
        btnClearLogs.setOnClickListener {
            val count = logsCount()
            AlertDialog.Builder(this)
                .setTitle(getString(R.string.clear_logs_title))
                .setMessage(getString(R.string.clear_logs_message, count))
                .setPositiveButton(getString(R.string.clear_logs_confirm)) { _, _ ->
                    sharedPref.edit().putString("notification_logs", "[]").apply()
                    populateLogs()
                    Toast.makeText(this, getString(R.string.logs_cleared), Toast.LENGTH_SHORT).show()
                }
                .setNegativeButton(getString(R.string.clear_logs_cancel), null)
                .show()
        }

        // GoBiz 1-Click Login & Auto-Sync Token Trigger
        btnGobizLogin.setOnClickListener {
            val url = inputWebhookUrl.text.toString().trim()
            val key = inputApiKey.text.toString().trim()
            val adminKey = inputAdminApiKey.text.toString().trim()
            val gobizEmail = inputGobizEmail.text.toString().trim()

            if (url.isEmpty()) {
                inputWebhookUrl.error = getString(R.string.gobiz_no_url)
                Toast.makeText(this, getString(R.string.gobiz_no_url_toast), Toast.LENGTH_SHORT).show()
                return@setOnClickListener
            }

            // K-03: jangan buka login GoBiz bila token akan dikirim lewat http publik.
            if (!UrlPolicy.isAllowed(url)) {
                inputWebhookUrl.error = getString(R.string.gobiz_url_blocked)
                return@setOnClickListener
            }
            if (UrlPolicy.isHttpPrivate(url)) {
                Toast.makeText(this, getString(R.string.gobiz_http_private_warn), Toast.LENGTH_LONG).show()
            }

            // Upload token sesudah login hanya menerima API key admin (H6).
            // Berhenti sebelum OTP terpakai bila kolom kedua masih kosong;
            // token webhook TIDAK dipakai sebagai pengganti.
            if (adminKey.isEmpty()) {
                inputAdminApiKey.error = getString(R.string.warn_admin_api_key_empty)
                Toast.makeText(this, getString(R.string.warn_admin_api_key_empty), Toast.LENGTH_LONG).show()
                return@setOnClickListener
            }

            // Auto-save settings first so GobizLoginActivity has latest config
            with(sharedPref.edit()) {
                putString("webhook_url", url)
                putString("custom_regex", inputCustomRegex.text.toString().trim())
                putString("package_whitelist", inputPackageWhitelist.text.toString().trim())
                apply()
            }
            // K-01: kedua kunci hanya ke penyimpanan terenkripsi. API key
            // admin ikut disimpan di sini agar upload token sesudah login
            // GoBiz memakai kunci yang baru diketik, walau tombol Simpan
            // belum ditekan.
            val keySaved = SecurePrefs.putApiKey(this, key)
            val adminKeySaved = SecurePrefs.putAdminApiKey(this, adminKey)
            // Email GoBiz yang baru diketik ikut tersimpan agar langsung
            // terisi otomatis di halaman login yang akan dibuka.
            val emailSaved = SecurePrefs.putGobizEmail(this, gobizEmail)
            if (!keySaved || !adminKeySaved || !emailSaved) {
                Toast.makeText(this, getString(R.string.gobiz_key_failed), Toast.LENGTH_LONG).show()
                return@setOnClickListener
            }

            val intent = Intent(this, GobizLoginActivity::class.java)
            startActivity(intent)
        }

        setupTabs(savedInstanceState?.getInt(KEY_CURRENT_TAB, R.id.tab_beranda) ?: R.id.tab_beranda)
        setupThemeToggle()
        setupPengaturanExtras()
        setupHistoryMenu()
        maybeShowWizard()
        updateSummary()
    }

    /**
     * K2: dialog penjelasan berbahasa Indonesia SEBELUM meminta POST_NOTIFICATIONS.
     * Izin hanya diminta sekali secara otomatis (flag notif_permission_asked);
     * sesudah ditolak, minta ulang hanya lewat tombol di kartu panduan.
     */
    private fun maybeRequestNotificationPermission() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) return
        if (ContextCompat.checkSelfPermission(this, Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED) {
            cardNotifGuide?.visibility = View.GONE
            return
        }
        val prefs = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        if (prefs.getBoolean(KEY_NOTIF_PERMISSION_ASKED, false)) {
            // Sudah pernah diminta & ditolak: jangan minta diam-diam, tampilkan kartu panduan.
            cardNotifGuide?.visibility = View.VISIBLE
            return
        }
        AlertDialog.Builder(this)
            .setTitle(getString(R.string.perm_title))
            .setMessage(getString(R.string.perm_message))
            .setPositiveButton(getString(R.string.perm_allow)) { _, _ ->
                prefs.edit().putBoolean(KEY_NOTIF_PERMISSION_ASKED, true).apply()
                ActivityCompat.requestPermissions(this, arrayOf(Manifest.permission.POST_NOTIFICATIONS), REQUEST_POST_NOTIFICATIONS)
            }
            .setNegativeButton(getString(R.string.perm_later)) { _, _ ->
                prefs.edit().putBoolean(KEY_NOTIF_PERMISSION_ASKED, true).apply()
                cardNotifGuide?.visibility = View.VISIBLE
            }
            .setCancelable(false)
            .show()
    }

    /** K2: bila izin ditolak, tampilkan kartu panduan menetap di layar utama. */
    override fun onRequestPermissionsResult(requestCode: Int, permissions: Array<out String>, grantResults: IntArray) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        if (requestCode == REQUEST_POST_NOTIFICATIONS) {
            if (grantResults.isNotEmpty() && grantResults[0] == PackageManager.PERMISSION_GRANTED) {
                cardNotifGuide?.visibility = View.GONE
                Toast.makeText(this, getString(R.string.perm_granted), Toast.LENGTH_SHORT).show()
            } else {
                cardNotifGuide?.visibility = View.VISIBLE
                Toast.makeText(this, getString(R.string.perm_denied), Toast.LENGTH_LONG).show()
            }
        }
    }

    private fun openAppSettings() {
        try {
            val intent = Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS).apply {
                data = Uri.parse("package:$packageName")
            }
            startActivity(intent)
        } catch (e: Exception) {
            Toast.makeText(this, getString(R.string.perm_open_settings_manual), Toast.LENGTH_LONG).show()
        }
    }

    override fun onResume() {
        super.onResume()
        updatePermissionStatus()
        updateBatteryStatus()
        updateLastActiveStatus()
        checkGopayTokenStatus()
        populateLogs()
        updateSummary()
        refreshWizardState()

        // H-03: coba kirim antrean tertunda setiap kali aplikasi dibuka.
        WebhookQueue.flush(this)

        // K3: aplikasi dibuka = masih aktif. Dicatat SETELAH updateLastActiveStatus
        // agar angka yang tampil adalah aktivitas terakhir SEBELUM dibuka kali ini.
        LastActive.record(this)

        // Pastikan pemeriksaan berkala pengingat refresh token terpasang
        // (jaring pengaman bila aplikasi dimatikan penghemat baterai).
        GobizTokenManager.scheduleRefreshReminderCheck(this)

        // Pengecekan otomatis silent refresh jika token sudah > 6 jam
        GobizTokenManager.checkAndSilentRefresh(this) { success, _ ->
            // H1: bila refresh gagal, perbarui status agar alasan gagal terlihat —
            // jangan biarkan teks "Merefresh..." menggantung.
            runOnUiThread {
                checkGopayTokenStatus()
            }
        }
    }

    /** K3: indikator "Terakhir aktif: dd/MM HH:mm" di kartu status. */
    private fun updateLastActiveStatus() {
        val lastActive = LastActive.getLastActive(this)
        lastActiveText.text = "Terakhir aktif: ${LastActive.format(lastActive)}"
        val lastBoot = LastActive.getLastBoot(this)
        if (lastBoot > 0L && lastBoot > lastActive) {
            restartHintText.text = "HP terakhir restart ${LastActive.format(lastBoot)} — buka aplikasi sekali untuk memastikan status hijau."
        } else {
            restartHintText.text = getString(R.string.restart_hint_default)
        }
    }

    /** Status: merah untuk nonaktif/bermasalah, hijau MikhPay untuk aktif — sama seperti warna titik. */
    private fun updatePermissionStatus() {
        if (isNotificationServiceEnabled()) {
            statusDot.setBackgroundResource(R.drawable.circle_green)
            statusText.text = getString(R.string.status_notif_enabled)
            statusText.setTextColor(ContextCompat.getColor(this, R.color.mp_primary))
            btnGrantPermission.visibility = View.GONE
        } else {
            statusDot.setBackgroundResource(R.drawable.circle_red)
            statusText.text = getString(R.string.status_notif_disabled)
            statusText.setTextColor(ContextCompat.getColor(this, R.color.mp_danger))
            btnGrantPermission.visibility = View.VISIBLE
        }
    }

    private fun updateBatteryStatus() {
        val pm = getSystemService(Context.POWER_SERVICE) as android.os.PowerManager
        if (pm.isIgnoringBatteryOptimizations(packageName)) {
            batteryStatusDot.setBackgroundResource(R.drawable.circle_green)
            batteryStatusText.text = getString(R.string.status_battery_ignored)
            batteryStatusText.setTextColor(ContextCompat.getColor(this, R.color.mp_primary))
            btnIgnoreBattery.visibility = View.GONE
        } else {
            batteryStatusDot.setBackgroundResource(R.drawable.circle_red)
            batteryStatusText.text = getString(R.string.status_battery_optimizing)
            batteryStatusText.setTextColor(ContextCompat.getColor(this, R.color.mp_danger))
            btnIgnoreBattery.visibility = View.VISIBLE
        }
    }

    private fun isNotificationServiceEnabled(): Boolean {
        val pkgName = packageName
        val flat = Settings.Secure.getString(contentResolver, "enabled_notification_listeners")
        if (!flat.isNullOrEmpty()) {
            val names = flat.split(":")
            for (name in names) {
                val cn = ComponentName.unflattenFromString(name)
                if (cn != null && cn.packageName == pkgName) {
                    return true
                }
            }
        }
        return false
    }

    private fun testWebhookConnection(url: String, apiKey: String) {
        // K-03: jangan kirim apa pun ke http publik.
        if (!UrlPolicy.isAllowed(url)) {
            Toast.makeText(this, getString(R.string.test_blocked_http), Toast.LENGTH_LONG).show()
            return
        }
        val client = OkHttpClient()
        val json = JSONObject()
        json.put("amount", "12345")
        json.put("test", true)
        json.put("sender", "com.mikhpay.forwarder")
        json.put("title", "MikhPay Webhook Test")
        json.put("body", "Uang masuk Rp 12.345 sukses terkirim dari forwarder.")
        json.put("timestamp", System.currentTimeMillis() / 1000)
        json.put("api_key", apiKey)

        val requestBody = json.toString().toRequestBody("application/json; charset=utf-8".toMediaTypeOrNull())
        // H-01: API key hanya lewat header X-API-Key + body JSON — TIDAK lewat query string.
        val request = Request.Builder()
            .url(url)
            .addHeader("X-API-Key", apiKey)
            .post(requestBody)
            .build()

        Toast.makeText(this, getString(R.string.test_running), Toast.LENGTH_SHORT).show()
        findViewById<TextView>(R.id.test_result_text)?.text = getString(R.string.test_running)

        client.newCall(request).enqueue(object : Callback {
            override fun onFailure(call: Call, e: IOException) {
                runOnUiThread {
                    // H-06: hasil tes dalam bahasa sehari-hari — tanpa JSON mentah / pesan exception.
                    Toast.makeText(this@MainActivity, getString(R.string.test_conn_failed), Toast.LENGTH_LONG).show()
                    findViewById<TextView>(R.id.test_result_text)?.text = getString(R.string.test_conn_failed)
                }
            }

            override fun onResponse(call: Call, response: Response) {
                val code = response.code
                response.close()
                runOnUiThread {
                    if (response.isSuccessful) {
                        Toast.makeText(this@MainActivity, getString(R.string.test_success), Toast.LENGTH_LONG).show()
                        findViewById<TextView>(R.id.test_result_text)?.text = getString(R.string.test_success)
                    } else {
                        Toast.makeText(this@MainActivity, getString(R.string.test_server_rejected, code), Toast.LENGTH_LONG).show()
                        findViewById<TextView>(R.id.test_result_text)?.text = getString(R.string.test_server_rejected, code)
                    }
                }
            }
        })
    }

    private fun simulateTestNotification() {
        val notificationManager = getSystemService(Context.NOTIFICATION_SERVICE) as android.app.NotificationManager
        val channelId = "mikhpay_test_channel"
        if (android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.O) {
            val channel = android.app.NotificationChannel(channelId, "MikhPay Simulator", android.app.NotificationManager.IMPORTANCE_DEFAULT)
            notificationManager.createNotificationChannel(channel)
        }

        // K1: notifikasi simulasi ditandai jelas [SIMULASI] (judul + isi) agar tidak
        // bisa dikira pembayaran nyata. Listener TIDAK meneruskannya ke webhook.
        val notification = androidx.core.app.NotificationCompat.Builder(this, channelId)
            .setContentTitle("[SIMULASI] Uang masuk Rp 25.045")
            .setContentText("[SIMULASI] Uang masuk sebesar Rp 25.045 dari Pelanggan Sukses — bukan pembayaran nyata")
            .setSmallIcon(R.mipmap.ic_launcher)
            .setAutoCancel(true)
            .build()

        notificationManager.notify(99, notification)
        Toast.makeText(this, getString(R.string.sim_shown), Toast.LENGTH_LONG).show()
    }

    private fun logsCount(): Int {
        val sharedPref = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        val logsStr = sharedPref.getString("notification_logs", "[]") ?: "[]"
        return try {
            org.json.JSONArray(logsStr).length()
        } catch (_: Exception) {
            0
        }
    }

    /**
     * H2: uji pola pada contoh teks memakai AmountParser yang SAMA dengan
     * listener — pola kosong berarti pola bawaan yang diuji, pola kustom
     * diuji sebagai langkah pertama persis seperti notifikasi nyata.
     */
    private fun testRegex() {
        val pattern = inputCustomRegex.text.toString().trim()
        val sample = "Uang masuk Rp 25.045 dari Pelanggan Sukses"
        if (pattern.isNotEmpty()) {
            try {
                Regex(pattern, RegexOption.IGNORE_CASE)
            } catch (e: Exception) {
                AlertDialog.Builder(this)
                    .setTitle(getString(R.string.regex_test_title))
                    .setMessage(getString(R.string.regex_test_invalid, e.message ?: ""))
                    .setPositiveButton("OK", null)
                    .show()
                return
            }
        }
        val nominal = AmountParser.extract("", sample, pattern)
        AlertDialog.Builder(this)
            .setTitle(getString(R.string.regex_test_title))
            .setMessage(
                if (nominal != null) getString(R.string.regex_test_match, sample, nominal)
                else getString(R.string.regex_test_no_match, sample)
            )
            .setPositiveButton("OK", null)
            .show()
    }

    private fun populateLogs() {
        logsContainer.removeAllViews()
        // H-03: tampilkan jumlah antrean tertunda bila ada.
        val pending = WebhookQueue.pendingCount(this)
        val queueHistory = findViewById<TextView>(R.id.queue_status_text_history)
        if (pending > 0) {
            queueStatusText.text = getString(R.string.queue_pending, pending)
            queueHistory?.text = getString(R.string.queue_pending, pending)
            queueHistory?.visibility = View.VISIBLE
        } else {
            queueStatusText.text = getString(R.string.beranda_queue_empty)
            queueHistory?.visibility = View.GONE
        }
        queueStatusText.visibility = View.VISIBLE
        val sharedPref = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        val logsStr = sharedPref.getString("notification_logs", "[]") ?: "[]"
        try {
            val jsonArray = org.json.JSONArray(logsStr)
            updateLastPayment(jsonArray)
            if (jsonArray.length() == 0) {
                // Keadaan kosong punya rumah: kartu radius 16 + ikon + teks,
                // gaya sama kartu lain di kedua mode.
                val emptyCard = android.widget.LinearLayout(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(android.widget.LinearLayout.LayoutParams.MATCH_PARENT, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT)
                    orientation = android.widget.LinearLayout.VERTICAL
                    gravity = android.view.Gravity.CENTER_HORIZONTAL
                    setPadding(dp(18), dp(28), dp(18), dp(28))
                    setBackgroundResource(R.drawable.bg_card)
                }
                val emptyIcon = ImageView(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(dp(44), dp(44))
                    setImageResource(R.drawable.ic_history)
                    setColorFilter(ContextCompat.getColor(this@MainActivity, R.color.mp_primary))
                    contentDescription = null
                }
                val emptyTv = TextView(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(android.widget.LinearLayout.LayoutParams.MATCH_PARENT, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT).apply {
                        setMargins(0, dp(12), 0, 0)
                    }
                    text = getString(R.string.logs_empty)
                    setTextColor(ContextCompat.getColor(this@MainActivity, R.color.mp_text))
                    textSize = 16f
                    setTypeface(null, android.graphics.Typeface.BOLD)
                    gravity = android.view.Gravity.CENTER
                }
                val emptyHint = TextView(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(android.widget.LinearLayout.LayoutParams.MATCH_PARENT, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT).apply {
                        setMargins(0, dp(4), 0, 0)
                    }
                    text = getString(R.string.logs_empty_hint)
                    setTextColor(ContextCompat.getColor(this@MainActivity, R.color.mp_muted))
                    textSize = 14f
                    gravity = android.view.Gravity.CENTER
                }
                emptyCard.addView(emptyIcon)
                emptyCard.addView(emptyTv)
                emptyCard.addView(emptyHint)
                logsContainer.addView(emptyCard)
                return
            }

            for (i in 0 until jsonArray.length()) {
                val log = jsonArray.getJSONObject(i)
                val status = log.optString("status", "")
                val sender = log.optString("sender", "").substringAfterLast(".")
                val amount = log.optString("amount", "")
                val message = log.optString("message", "")
                val detail = log.optString("detail", "")
                val eventId = log.optString("event_id", "")
                val timestamp = log.optLong("timestamp", 0)

                // H4: tanggal dd/MM HH:mm ("Kemarin" untuk kemarin).
                val timeStr = formatLogTime(timestamp)
                // H4: status berbahasa Indonesia.
                val statusLabel = mapStatusLabel(status)

                val row = android.widget.LinearLayout(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(android.widget.LinearLayout.LayoutParams.MATCH_PARENT, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT).apply {
                        setMargins(0, 0, 0, 12)
                    }
                    orientation = android.widget.LinearLayout.VERTICAL
                    setPadding(36, 36, 36, 36)
                    setBackgroundResource(R.drawable.bg_card)
                }

                val header = android.widget.LinearLayout(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(android.widget.LinearLayout.LayoutParams.MATCH_PARENT, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT)
                    orientation = android.widget.LinearLayout.HORIZONTAL
                }

                val senderTv = TextView(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(0, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT, 1f)
                    text = "${sender.uppercase()} - Rp $amount"
                    setTextColor(ContextCompat.getColor(this@MainActivity, R.color.mp_text))
                    textSize = 15f
                    setTypeface(null, android.graphics.Typeface.BOLD)
                }

                val statusTv = TextView(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(android.widget.LinearLayout.LayoutParams.WRAP_CONTENT, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT)
                    text = statusLabel
                    textSize = 12f
                    setTypeface(null, android.graphics.Typeface.BOLD)
                    setPadding(24, 8, 24, 8)
                    if (status == "SUCCESS") {
                        setBackgroundResource(R.drawable.bg_chip_mint)
                        setTextColor(ContextCompat.getColor(this@MainActivity, R.color.mp_primary))
                    } else if (status == "SIMULASI") {
                        setBackgroundResource(R.drawable.bg_chip_mint)
                        setTextColor(ContextCompat.getColor(this@MainActivity, R.color.mp_muted))
                    } else {
                        setBackgroundResource(R.drawable.bg_chip_danger)
                        setTextColor(ContextCompat.getColor(this@MainActivity, R.color.mp_danger))
                    }
                }

                header.addView(senderTv)
                header.addView(statusTv)

                val detailTv = TextView(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(android.widget.LinearLayout.LayoutParams.MATCH_PARENT, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT).apply {
                        setMargins(0, 6, 0, 0)
                    }
                    text = "[$timeStr] $message"
                    setTextColor(ContextCompat.getColor(this@MainActivity, R.color.mp_muted))
                    textSize = 13f
                }

                row.addView(header)
                row.addView(detailTv)

                // H4: isi mentah respons server disembunyikan di balik "Lihat detail".
                var rawDetailTv: TextView? = null
                if (detail.isNotEmpty()) {
                    rawDetailTv = TextView(this).apply {
                        layoutParams = android.widget.LinearLayout.LayoutParams(android.widget.LinearLayout.LayoutParams.MATCH_PARENT, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT).apply {
                            setMargins(0, 6, 0, 0)
                        }
                        text = detail
                        setTextColor(ContextCompat.getColor(this@MainActivity, R.color.mp_muted))
                        textSize = 12f
                        visibility = View.GONE
                    }
                    row.addView(rawDetailTv)
                }

                // H4: aksi per baris — Kirim Ulang (baris gagal), Salin, Lihat detail.
                val actions = android.widget.LinearLayout(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(android.widget.LinearLayout.LayoutParams.MATCH_PARENT, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT).apply {
                        setMargins(0, 10, 0, 0)
                    }
                    orientation = android.widget.LinearLayout.HORIZONTAL
                }

                fun actionView(label: String, onClick: () -> Unit): TextView {
                    return TextView(this).apply {
                        layoutParams = android.widget.LinearLayout.LayoutParams(android.widget.LinearLayout.LayoutParams.WRAP_CONTENT, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT).apply {
                            setMargins(0, 0, 16, 0)
                        }
                        text = label
                        setTextColor(ContextCompat.getColor(this@MainActivity, R.color.mp_primary))
                        textSize = 13f
                        setTypeface(null, android.graphics.Typeface.BOLD)
                        setPadding(8, 4, 8, 4)
                        isClickable = true
                        setOnClickListener { onClick() }
                    }
                }

                val canRetry = (status == "FAILED" || status == "ERROR" || status == "SERVER_ERROR") && eventId.isNotEmpty()
                if (canRetry) {
                    actions.addView(actionView(getString(R.string.log_retry)) {
                        // H4 + H-03: kirim ulang memakai antrean (event_id sama → tidak dobel voucher).
                        if (WebhookQueue.retryNow(this@MainActivity, eventId)) {
                            Toast.makeText(this@MainActivity, getString(R.string.log_retry_sent), Toast.LENGTH_LONG).show()
                        } else {
                            Toast.makeText(this@MainActivity, getString(R.string.log_retry_failed), Toast.LENGTH_LONG).show()
                        }
                        populateLogs()
                    })
                }
                actions.addView(actionView(getString(R.string.log_copy)) {
                    val clip = ClipData.newPlainText(
                        "MikhPay log",
                        "[$timeStr] ${sender.uppercase()} - Rp $amount - $statusLabel: $message"
                    )
                    (getSystemService(Context.CLIPBOARD_SERVICE) as ClipboardManager).setPrimaryClip(clip)
                    Toast.makeText(this@MainActivity, getString(R.string.log_copied), Toast.LENGTH_SHORT).show()
                })
                if (rawDetailTv != null) {
                    val toggle = actionView(getString(R.string.log_show_detail)) {}
                    toggle.setOnClickListener {
                        if (rawDetailTv.visibility == View.GONE) {
                            rawDetailTv.visibility = View.VISIBLE
                            toggle.text = getString(R.string.log_hide_detail)
                        } else {
                            rawDetailTv.visibility = View.GONE
                            toggle.text = getString(R.string.log_show_detail)
                        }
                    }
                    actions.addView(toggle)
                }
                if (actions.childCount > 0) {
                    row.addView(actions)
                }

                logsContainer.addView(row)
            }
        } catch (e: Exception) {
            e.printStackTrace()
        }
    }

    /** H4: "dd/MM HH:mm" hari ini / "Kemarin HH:mm" / "dd/MM HH:mm" untuk yang lebih lama. */
    private fun formatLogTime(timestamp: Long): String {
        if (timestamp <= 0L) return "-"
        val date = Date(timestamp)
        val timeFmt = SimpleDateFormat("HH:mm", Locale.getDefault())
        val dateFmt = SimpleDateFormat("dd/MM HH:mm", Locale.getDefault())
        val cal = Calendar.getInstance()
        val todayYear = cal.get(Calendar.YEAR)
        val todayDay = cal.get(Calendar.DAY_OF_YEAR)
        cal.time = date
        val logYear = cal.get(Calendar.YEAR)
        val logDay = cal.get(Calendar.DAY_OF_YEAR)
        return when {
            logYear == todayYear && logDay == todayDay -> dateFmt.format(date)
            logYear == todayYear && logDay == todayDay - 1 -> getString(R.string.log_time_yesterday, timeFmt.format(date))
            else -> dateFmt.format(date)
        }
    }

    /** H4: status mentah → label Indonesia sesuai SEBABNYA, bukan satu label untuk semua gagal. */
    private fun mapStatusLabel(status: String): String {
        return when (status) {
            "SUCCESS" -> getString(R.string.log_status_sent)
            "FAILED" -> getString(R.string.log_status_conn_failed)
            "ERROR" -> getString(R.string.log_status_rejected)
            "SIMULASI" -> getString(R.string.log_status_sim)
            "DITOLAK" -> getString(R.string.log_status_blocked)
            "NOMINAL_TAK_TERBACA" -> getString(R.string.log_status_amount_unread)
            "URL_DITOLAK" -> getString(R.string.log_status_url_blocked)
            "SERVER_ERROR" -> getString(R.string.log_status_server_error)
            "ANTREAN_KEDALUWARSA" -> getString(R.string.log_status_queue_expired)
            else -> status
        }
    }

    /**
     * H1: baris status token + waktu refresh terakhir dari
     * KEY_LAST_REFRESH_STATUS / KEY_LAST_REFRESH_TIME. Dipakai di semua
     * cabang bukan-aktif agar alasan gagal selalu terlihat.
     */
    private fun refreshStatusLine(): String {
        val prefs = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        val lastRefresh = prefs.getLong(GobizTokenManager.KEY_LAST_REFRESH_TIME, 0L)
        val lastStatus = prefs.getString(GobizTokenManager.KEY_LAST_REFRESH_STATUS, "") ?: ""
        val timePart = if (lastRefresh > 0L) {
            SimpleDateFormat("dd/MM HH:mm", Locale.getDefault()).format(Date(lastRefresh))
        } else {
            getString(R.string.refresh_never)
        }
        return if (lastStatus.isNotEmpty()) {
            getString(R.string.refresh_line, timePart, lastStatus)
        } else {
            "Terakhir diperbarui: $timePart"
        }
    }

    /**
     * Sesi GoBiz mati: refresh terakhir gagal karena sesi kedaluwarsa
     * (status yang disimpan GobizTokenManager saat silent refresh timeout).
     * Token di server bisa masih aktif, tapi tanpa login ulang token itu
     * akan mati dan tidak bisa diperbarui — keadaan bahaya, kartu merah.
     * Sesudah login/refresh sukses status berubah "Sukses diperbarui",
     * jadi kartu otomatis kembali hijau.
     */
    private fun isSessionDeadRefresh(): Boolean {
        val lastStatus = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
            .getString(GobizTokenManager.KEY_LAST_REFRESH_STATUS, "") ?: ""
        return lastStatus.contains("Sesi GoBiz kedaluwarsa")
    }

    /** Kegagalan refresh berturut-turut (direset sukses/login manual). */
    private fun refreshFailCount(): Int =
        getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
            .getInt(GobizTokenManager.KEY_REFRESH_FAIL_COUNT, 0)

    /**
     * Refresh terakhir gagal karena portal lambat/offline (bukan sesi
     * mati): kartu kuning + Perlu Diperbaiki, bukan merah dan bukan hijau
     * "Semua Jalan" — status tetap jujur walau token server masih aktif.
     * Merah hanya untuk sesi mati atau 2 kegagalan berturut-turut.
     */
    /**
     * Sesi GoBiz terbukti hidup tapi token belum berotasi pada percobaan
     * terakhir: bukan kegagalan, kartu tetap hijau selama token server
     * aktif, dicoba lagi siklus refresh berikut.
     */
    private fun isSessionAliveNoRotation(): Boolean {
        val lastStatus = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
            .getString(GobizTokenManager.KEY_LAST_REFRESH_STATUS, "") ?: ""
        return lastStatus.contains("Sesi hidup, token belum berotasi")
    }

    /**
     * Diagnostik percobaan refresh terakhir TANPA nilai token: jam
     * percobaan, hitungan gagal beruntun, kategori halaman akhir
     * (login/portal), token terlihat sama/baru/tidak ada, refresh_token
     * ada/tidak. Ringkas, hanya di tab GoBiz.
     */
    private fun refreshDiagLine(): String {
        val prefs = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        val attempt = prefs.getLong(GobizTokenManager.KEY_LAST_ATTEMPT_TIME, 0L)
        if (attempt == 0L) return ""
        val time = SimpleDateFormat("dd/MM HH:mm", Locale.getDefault()).format(Date(attempt))
        val urlCat = prefs.getString(GobizTokenManager.KEY_DIAG_URL_CATEGORY, "") ?: ""
        val tokenState = prefs.getString(GobizTokenManager.KEY_DIAG_TOKEN_STATE, "") ?: ""
        val refreshPresent = prefs.getBoolean(GobizTokenManager.KEY_DIAG_REFRESH_PRESENT, false)
        val parts = mutableListOf("Percobaan terakhir: $time", "gagal beruntun ${refreshFailCount()}")
        if (urlCat.isNotEmpty()) parts.add("halaman: $urlCat")
        if (tokenState.isNotEmpty()) parts.add("token: $tokenState")
        parts.add("refresh_token: ${if (refreshPresent) "ada" else "tidak ada"}")
        return parts.joinToString(" • ")
    }

    private fun isOfflineRefreshFailure(): Boolean {
        val lastStatus = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
            .getString(GobizTokenManager.KEY_LAST_REFRESH_STATUS, "") ?: ""
        return lastStatus.contains("Portal GoBiz lambat/offline")
    }

    /**
     * H1: atur baris status GoPay (titik + teks + visibilitas Sync) dan
     * BORDER kartu token: kedaluwarsa/mati = merah jelas, belum terhubung
     * = kuning, aktif = seperti biasa — di kartu Beranda dan tab GoBiz,
     * kedua mode terang/gelap (warna dari mp_danger/mp_warn per mode).
     */
    private fun setGopayStatus(dotRes: Int, text: String, state: TokenCardState, showSync: Boolean) {
        gopayStatusDot.setBackgroundResource(dotRes)
        gopayStatusText.text = text
        // Teks di kartu hijau tab GoBiz selalu putih; warna status di titik + border.
        gopayStatusText.setTextColor(Color.WHITE)
        btnQuickSyncToken.visibility = View.VISIBLE
        gopayActive = !showSync
        gopayChecked = true
        tokenCardState = state
        findViewById<TextView>(R.id.beranda_gopay_text)?.text = text
        findViewById<TextView>(R.id.gobiz_last_sync_text)?.text =
            listOf(refreshStatusLine(), refreshDiagLine()).filter { it.isNotEmpty() }.joinToString("\n")
        findViewById<View>(R.id.beranda_token_card)?.setBackgroundResource(
            when (state) {
                TokenCardState.ACTIVE -> R.drawable.bg_card
                TokenCardState.EXPIRED -> R.drawable.bg_card_danger
                TokenCardState.NOT_CONNECTED -> R.drawable.bg_card_warn
            }
        )
        findViewById<View>(R.id.gobiz_token_card)?.setBackgroundResource(
            when (state) {
                TokenCardState.ACTIVE -> R.drawable.bg_status_ok
                TokenCardState.EXPIRED -> R.drawable.bg_token_card_danger
                TokenCardState.NOT_CONNECTED -> R.drawable.bg_token_card_warn
            }
        )
        updateSummary()
    }

    private fun checkGopayTokenStatus() {
        val sharedPref = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        val webhookUrl = sharedPref.getString("webhook_url", "") ?: ""
        // H6: api.php?action=gopay_status hanya menerima API key admin.
        val apiKey = SecurePrefs.getAdminApiKey(this)

        if (webhookUrl.isEmpty()) {
            setGopayStatus(R.drawable.circle_red, getString(R.string.gopay_no_url), TokenCardState.NOT_CONNECTED, true)
            return
        }

        if (apiKey.isEmpty()) {
            setGopayStatus(R.drawable.circle_red, getString(R.string.gopay_no_admin_key), TokenCardState.NOT_CONNECTED, true)
            return
        }

        // K-03: jangan kirim API key ke http publik, bahkan untuk cek status.
        if (!UrlPolicy.isAllowed(webhookUrl)) {
            setGopayStatus(R.drawable.circle_red, getString(R.string.gopay_url_blocked), TokenCardState.NOT_CONNECTED, true)
            return
        }

        // H-01: API key hanya lewat header X-API-Key — TIDAK lewat query string.
        val base = GobizTokenManager.resolveApiUrl(webhookUrl, "gopay_status")

        val client = OkHttpClient.Builder().build()
        val request = Request.Builder()
            .url(base)
            .addHeader("X-API-Key", apiKey)
            .get()
            .build()

        client.newCall(request).enqueue(object : Callback {
            override fun onFailure(call: Call, e: IOException) {
                runOnUiThread {
                    // H1: gagal koneksi bukan lagi "Server Offline" menggantung —
                    // tampilkan ajakan Sync + alasan terakhir yang tersimpan.
                    setGopayStatus(
                        R.drawable.circle_red,
                        "${getString(R.string.gopay_offline)}\n${refreshStatusLine()}",
                        // Sesi mati / 2 gagal beruntun tetap bahaya walau
                        // server tak menjawab.
                        if (isSessionDeadRefresh() || refreshFailCount() >= 2) TokenCardState.EXPIRED
                        else TokenCardState.NOT_CONNECTED,
                        true
                    )
                }
            }

            override fun onResponse(call: Call, response: Response) {
                // H-06: isi respons tidak ditulis ke log; hanya dipakai untuk status.
                val respBody = response.body?.string() ?: ""
                response.close()
                runOnUiThread {
                    if (response.isSuccessful) {
                        try {
                            val json = JSONObject(respBody)
                            val isConnected = json.optBoolean("is_connected", false)
                            val tokenStatus = json.optString("token_status", "active")
                            val merchantName = json.optString("merchant_name", "")

                            if (!isConnected) {
                                setGopayStatus(
                                    R.drawable.circle_red,
                                    "${getString(R.string.gopay_not_connected)}\n${refreshStatusLine()}",
                                    TokenCardState.NOT_CONNECTED,
                                    true
                                )
                            } else if (tokenStatus == "expired") {
                                setGopayStatus(
                                    R.drawable.circle_red,
                                    "${getString(R.string.gopay_expired_refreshing)}\n${refreshStatusLine()}",
                                    TokenCardState.EXPIRED,
                                    true
                                )

                                // Coba silent auto-recovery jika sesi cookie di HP masih tersimpan.
                                // H1: callback gagal KINI JUGA memperbarui teks — tidak lagi
                                // menggantung di "Merefresh..." bila refresh gagal.
                                GobizTokenManager.checkAndSilentRefresh(this@MainActivity, force = true) { success, msg ->
                                    runOnUiThread {
                                        if (success) {
                                            checkGopayTokenStatus()
                                        } else {
                                            setGopayStatus(
                                                R.drawable.circle_red,
                                                "${getString(R.string.gopay_refresh_failed, msg.take(100))}\n${refreshStatusLine()}",
                                                TokenCardState.EXPIRED,
                                                true
                                            )
                                        }
                                    }
                                }
                            } else {
                                val lastRefresh = sharedPref.getLong(GobizTokenManager.KEY_LAST_REFRESH_TIME, 0L)
                                val refreshNote = if (lastRefresh > 0) {
                                    val sdf = SimpleDateFormat("dd/MM HH:mm", Locale.getDefault())
                                    " (Auto: ${sdf.format(Date(lastRefresh))})"
                                } else ""
                                val label = if (merchantName.isNotEmpty()) {
                                    getString(R.string.gopay_merchant_active, merchantName, refreshNote)
                                } else {
                                    getString(R.string.gopay_active, refreshNote)
                                }
                                if (isSessionDeadRefresh() || refreshFailCount() >= 2) {
                                    // Token server masih aktif, tapi sesi GoBiz mati
                                    // (atau refresh gagal 2x beruntun): token tidak
                                    // bisa diperbarui tanpa login ulang. Kartu merah
                                    // + masuk daftar Perlu Diperbaiki, bukan hijau
                                    // "Semua Jalan".
                                    setGopayStatus(
                                        R.drawable.circle_red,
                                        "$label\n${getString(R.string.gopay_session_dead)}",
                                        TokenCardState.EXPIRED,
                                        true
                                    )
                                } else if (isSessionAliveNoRotation()) {
                                    // Sesi hidup, token belum berotasi: hijau,
                                    // bukan Perlu Diperbaiki.
                                    setGopayStatus(
                                        R.drawable.circle_green,
                                        "$label\n${getString(R.string.gopay_session_alive_no_rotation)}",
                                        TokenCardState.ACTIVE,
                                        false
                                    )
                                } else if (isOfflineRefreshFailure()) {
                                    // Gagal pertama karena lambat/offline: kuning +
                                    // Perlu Diperbaiki, akan dicoba lagi alarm
                                    // berikutnya — bukan merah, bukan Semua Jalan.
                                    setGopayStatus(
                                        R.drawable.circle_red,
                                        "$label\n${getString(R.string.gopay_refresh_offline)}",
                                        TokenCardState.NOT_CONNECTED,
                                        true
                                    )
                                } else {
                                    setGopayStatus(R.drawable.circle_green, label, TokenCardState.ACTIVE, false)
                                }
                            }
                        } catch (e: Exception) {
                            // ignore parse errors
                        }
                    }
                }
            }
        })
    }

    // ================= Rombak tampilan: tab, ringkasan, wizard =================
    // Hanya tampilan/navigasi; logika forwarder, token, antrean, dan
    // notifikasi tidak berubah.

    private fun dp(value: Int): Int = (value * resources.displayMetrics.density).toInt()

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        outState.putInt(KEY_CURRENT_TAB, currentTabId)
    }

    /** Pilihan tema Terang/Gelap/Ikuti Sistem di tab Pengaturan. */
    private fun setupThemeToggle() {
        val group = findViewById<RadioGroup>(R.id.theme_group) ?: return
        val prefs = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        group.check(when (prefs.getString(KEY_THEME_MODE, "system")) {
            "light" -> R.id.theme_light
            "dark" -> R.id.theme_dark
            else -> R.id.theme_system
        })
        group.setOnCheckedChangeListener { _, checkedId ->
            val value = when (checkedId) {
                R.id.theme_light -> "light"
                R.id.theme_dark -> "dark"
                else -> "system"
            }
            if (prefs.getString(KEY_THEME_MODE, "system") != value) {
                prefs.edit().putString(KEY_THEME_MODE, value).apply()
                // Berlaku langsung: AppCompat memuat ulang layar dengan tema
                // baru; tab aktif dipertahankan lewat onSaveInstanceState.
                applySavedTheme(this)
            }
        }
    }

    private fun setupTabs(initialTabId: Int = R.id.tab_beranda) {
        val tabs = listOf(
            Triple(R.id.tab_beranda, R.id.panel_beranda, Pair(R.id.tab_beranda_icon, R.id.tab_beranda_label)),
            Triple(R.id.tab_riwayat, R.id.panel_riwayat, Pair(R.id.tab_riwayat_icon, R.id.tab_riwayat_label)),
            Triple(R.id.tab_pengaturan, R.id.panel_pengaturan, Pair(R.id.tab_pengaturan_icon, R.id.tab_pengaturan_label)),
            Triple(R.id.tab_gobiz, R.id.panel_gobiz, Pair(R.id.tab_gobiz_icon, R.id.tab_gobiz_label))
        )
        fun select(selected: Int) {
            currentTabId = selected
            for ((tabId, panelId, iconLabel) in tabs) {
                val active = tabId == selected
                findViewById<View>(panelId)?.visibility = if (active) View.VISIBLE else View.GONE
                findViewById<View>(tabId)?.setBackgroundResource(
                    if (active) R.drawable.bg_tab_selected else 0
                )
                val tint = ContextCompat.getColor(
                    this, if (active) R.color.mp_primary else R.color.mp_muted
                )
                findViewById<ImageView>(iconLabel.first)?.setColorFilter(tint)
                findViewById<TextView>(iconLabel.second)?.setTextColor(tint)
            }
        }
        for ((tabId, _, _) in tabs) {
            findViewById<View>(tabId)?.setOnClickListener { select(tabId) }
        }
        select(initialTabId)
    }

    private fun showTab(tabId: Int) {
        findViewById<View>(tabId)?.performClick()
    }

    /** Kartu besar Beranda: "Semua Jalan" atau daftar masalah + Perbaiki. */
    private fun updateSummary() {
        val card = findViewById<View>(R.id.summary_card) ?: return
        val problemsBox = findViewById<android.widget.LinearLayout>(R.id.summary_problems) ?: return
        val pm = getSystemService(Context.POWER_SERVICE) as android.os.PowerManager
        val serverReady = inputWebhookUrl.text.toString().trim().isNotEmpty() &&
            SecurePrefs.getApiKey(this).isNotEmpty() &&
            SecurePrefs.getAdminApiKey(this).isNotEmpty()

        val problems = mutableListOf<Pair<String, () -> Unit>>()
        if (!isNotificationServiceEnabled()) {
            problems.add(getString(R.string.problem_notif) to { btnGrantPermission.performClick() })
        }
        if (!pm.isIgnoringBatteryOptimizations(packageName)) {
            problems.add(getString(R.string.problem_battery) to { btnIgnoreBattery.performClick() })
        }
        if (!serverReady) {
            problems.add(getString(R.string.problem_server) to { showTab(R.id.tab_pengaturan) })
        } else if (gopayChecked && !gopayActive) {
            problems.add(getString(R.string.problem_gopay) to { showTab(R.id.tab_gobiz) })
        }

        val title = findViewById<TextView>(R.id.summary_title)
        val body = findViewById<TextView>(R.id.summary_body)
        val icon = findViewById<ImageView>(R.id.summary_icon)
        problemsBox.removeAllViews()
        if (problems.isEmpty()) {
            card.setBackgroundResource(R.drawable.bg_status_ok)
            title?.text = getString(R.string.summary_ok_title)
            title?.setTextColor(Color.WHITE)
            body?.text = getString(R.string.summary_ok_body)
            body?.setTextColor(Color.WHITE)
            icon?.setImageResource(R.drawable.ic_check)
            icon?.setColorFilter(ContextCompat.getColor(this, R.color.mp_primary))
        } else {
            // Token kedaluwarsa/mati: border kartu ringkasan ikut merah.
            card.setBackgroundResource(
                if (tokenCardState == TokenCardState.EXPIRED) R.drawable.bg_status_warn_danger
                else R.drawable.bg_status_warn
            )
            title?.text = getString(R.string.summary_bad_title)
            title?.setTextColor(ContextCompat.getColor(this, R.color.mp_text))
            body?.text = getString(R.string.summary_bad_body, problems.size)
            body?.setTextColor(ContextCompat.getColor(this, R.color.mp_text))
            icon?.setImageResource(R.drawable.ic_alert)
            icon?.setColorFilter(ContextCompat.getColor(this, R.color.mp_warn))
            for ((label, fix) in problems) {
                val row = android.widget.LinearLayout(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(
                        android.widget.LinearLayout.LayoutParams.MATCH_PARENT,
                        android.widget.LinearLayout.LayoutParams.WRAP_CONTENT
                    ).apply { setMargins(0, dp(8), 0, 0) }
                    orientation = android.widget.LinearLayout.HORIZONTAL
                    gravity = android.view.Gravity.CENTER_VERTICAL
                }
                row.addView(TextView(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(
                        0, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT, 1f
                    )
                    text = "•  $label"
                    setTextColor(ContextCompat.getColor(this@MainActivity, R.color.mp_text))
                    textSize = 14f
                })
                row.addView(Button(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(
                        android.widget.LinearLayout.LayoutParams.WRAP_CONTENT,
                        android.widget.LinearLayout.LayoutParams.WRAP_CONTENT
                    )
                    text = getString(R.string.summary_fix)
                    isAllCaps = false
                    textSize = 13f
                    setTextColor(Color.WHITE)
                    backgroundTintList = android.content.res.ColorStateList.valueOf(
                        ContextCompat.getColor(this@MainActivity, R.color.mp_primary)
                    )
                    setOnClickListener { fix() }
                })
                problemsBox.addView(row)
            }
        }
    }

    /** Pembayaran terakhir yang berhasil diteruskan, untuk kartu Beranda. */
    private fun updateLastPayment(logs: org.json.JSONArray) {
        val amountTv = findViewById<TextView>(R.id.last_payment_text) ?: return
        val detailTv = findViewById<TextView>(R.id.last_payment_detail)
        for (i in 0 until logs.length()) {
            val log = logs.optJSONObject(i) ?: continue
            if (log.optString("status", "") == "SUCCESS") {
                amountTv.text = "Rp ${log.optString("amount", "")}"
                amountTv.textSize = 20f
                val sender = log.optString("sender", "").substringAfterLast(".").uppercase()
                detailTv?.text = "${formatLogTime(log.optLong("timestamp", 0))} • $sender"
                return
            }
        }
        amountTv.text = getString(R.string.beranda_last_payment_empty)
        amountTv.textSize = 15f
        detailTv?.text = ""
    }

    /** Tempel dari papan klip + buka/tutup Pengaturan Lanjutan. */
    private fun setupPengaturanExtras() {
        fun pasteInto(target: EditText) {
            val clipboard = getSystemService(Context.CLIPBOARD_SERVICE) as ClipboardManager
            val text = clipboard.primaryClip?.takeIf { it.itemCount > 0 }
                ?.getItemAt(0)?.coerceToText(this)?.toString()?.trim().orEmpty()
            if (text.isEmpty()) {
                Toast.makeText(this, getString(R.string.paste_empty), Toast.LENGTH_LONG).show()
            } else {
                target.setText(text)
                target.setSelection(text.length)
            }
        }
        findViewById<View>(R.id.btn_paste_url)?.setOnClickListener { pasteInto(inputWebhookUrl) }
        findViewById<View>(R.id.btn_paste_token)?.setOnClickListener { pasteInto(inputApiKey) }
        findViewById<View>(R.id.btn_paste_admin)?.setOnClickListener { pasteInto(inputAdminApiKey) }

        val container = findViewById<View>(R.id.advanced_container)
        val arrow = findViewById<TextView>(R.id.advanced_arrow)
        findViewById<View>(R.id.advanced_header)?.setOnClickListener {
            val open = container?.visibility != View.VISIBLE
            container?.visibility = if (open) View.VISIBLE else View.GONE
            arrow?.text = if (open) "▾" else "▸"
        }
    }

    /** Simulasi + Hapus Riwayat pindah ke menu titik tiga tab Riwayat. */
    private fun setupHistoryMenu() {
        val anchor = findViewById<View>(R.id.btn_history_menu) ?: return
        anchor.setOnClickListener {
            val menu = PopupMenu(this, anchor)
            menu.menu.add(0, 1, 0, getString(R.string.btn_simulate))
            menu.menu.add(0, 2, 1, getString(R.string.btn_clear_logs))
            menu.setOnMenuItemClickListener { item ->
                when (item.itemId) {
                    1 -> btnSimulateNotif.performClick()
                    2 -> btnClearLogs.performClick()
                }
                true
            }
            menu.show()
        }
    }

    // ---- Wizard pertama kali (4 langkah) ----

    private fun wizardConfigured(): Boolean {
        val prefs = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        return !prefs.getString("webhook_url", "").isNullOrEmpty() &&
            SecurePrefs.getApiKey(this).isNotEmpty() &&
            SecurePrefs.getAdminApiKey(this).isNotEmpty()
    }

    private fun maybeShowWizard() {
        val prefs = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        // Pengguna lama yang sudah terkonfigurasi tidak pernah diganggu.
        if (wizardConfigured() || prefs.getBoolean(KEY_WIZARD_DISMISSED, false)) return
        findViewById<EditText>(R.id.wizard_input_url)?.setText(inputWebhookUrl.text)
        findViewById<EditText>(R.id.wizard_input_token)?.setText(inputApiKey.text)
        findViewById<EditText>(R.id.wizard_input_admin)?.setText(inputAdminApiKey.text)
        findViewById<View>(R.id.wizard_overlay)?.visibility = View.VISIBLE
        wizardStep = 1
        renderWizard()

        findViewById<View>(R.id.btn_wizard_skip)?.setOnClickListener { dismissWizard() }
        findViewById<View>(R.id.btn_wizard_back)?.setOnClickListener {
            if (wizardStep > 1) { wizardStep--; renderWizard() }
        }
        findViewById<View>(R.id.btn_wizard_primary)?.setOnClickListener { wizardPrimary() }
    }

    private fun dismissWizard() {
        getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
            .edit().putBoolean(KEY_WIZARD_DISMISSED, true).apply()
        findViewById<View>(R.id.wizard_overlay)?.visibility = View.GONE
        updateSummary()
    }

    private fun wizardPrimary() {
        when (wizardStep) {
            1 -> {
                val url = findViewById<EditText>(R.id.wizard_input_url)?.text.toString().trim()
                val token = findViewById<EditText>(R.id.wizard_input_token)?.text.toString().trim()
                val admin = findViewById<EditText>(R.id.wizard_input_admin)?.text.toString().trim()
                if (url.isEmpty() || token.isEmpty() || admin.isEmpty()) {
                    Toast.makeText(this, getString(R.string.wizard_server_incomplete), Toast.LENGTH_LONG).show()
                    return
                }
                if (!UrlPolicy.isAllowed(url)) {
                    Toast.makeText(this, getString(R.string.err_url_public_http), Toast.LENGTH_LONG).show()
                    return
                }
                // Simpan lewat jalur yang sama seperti tab Pengaturan.
                inputWebhookUrl.setText(url)
                inputApiKey.setText(token)
                inputAdminApiKey.setText(admin)
                btnSave.performClick()
                wizardStep = 2
                renderWizard()
            }
            2 -> if (isNotificationServiceEnabled()) {
                wizardStep = 3; renderWizard()
            } else {
                btnGrantPermission.performClick()
            }
            3 -> {
                val pm = getSystemService(Context.POWER_SERVICE) as android.os.PowerManager
                if (pm.isIgnoringBatteryOptimizations(packageName)) {
                    wizardStep = 4; renderWizard()
                } else {
                    btnIgnoreBattery.performClick()
                }
            }
            else -> {
                // Login GoBiz memakai listener lama (validasi + simpan +
                // buka GobizLoginActivity). Wizard ditutup agar sesudah
                // login pengguna mendarat di Beranda.
                dismissWizard()
                btnGobizLogin.performClick()
            }
        }
    }

    /** Segarkan tanda centang langkah wizard sesudah kembali dari pengaturan sistem. */
    private fun refreshWizardState() {
        val overlay = findViewById<View>(R.id.wizard_overlay) ?: return
        if (overlay.visibility != View.VISIBLE) return
        renderWizard()
    }

    private fun renderWizard() {
        val titles = listOf(
            getString(R.string.wizard1_title), getString(R.string.wizard2_title),
            getString(R.string.wizard3_title), getString(R.string.wizard4_title)
        )
        val pm = getSystemService(Context.POWER_SERVICE) as android.os.PowerManager
        val done = listOf(
            wizardConfigured(),
            isNotificationServiceEnabled(),
            pm.isIgnoringBatteryOptimizations(packageName),
            gopayActive
        )
        findViewById<TextView>(R.id.wizard_step_text)?.text =
            getString(R.string.wizard_step_of, wizardStep)
        findViewById<TextView>(R.id.wizard_title)?.text = titles[wizardStep - 1]
        for (step in 1..4) {
            findViewById<View>(
                resources.getIdentifier("wizard_step_$step", "id", packageName)
            )?.visibility = if (step == wizardStep) View.VISIBLE else View.GONE
            findViewById<View>(
                resources.getIdentifier("wizard_dot_$step", "id", packageName)
            )?.setBackgroundResource(
                if (done[step - 1] || step == wizardStep) R.drawable.circle_green
                else R.drawable.circle_grey
            )
        }
        findViewById<View>(R.id.wizard_step_2_done)?.visibility =
            if (done[1]) View.VISIBLE else View.GONE
        findViewById<View>(R.id.wizard_step_3_done)?.visibility =
            if (done[2]) View.VISIBLE else View.GONE
        findViewById<View>(R.id.btn_wizard_back)?.visibility =
            if (wizardStep > 1) View.VISIBLE else View.GONE
        val primary = findViewById<Button>(R.id.btn_wizard_primary)
        primary?.text = when {
            wizardStep == 2 && !done[1] -> getString(R.string.wizard2_btn)
            wizardStep == 3 && !done[2] -> getString(R.string.wizard3_btn)
            wizardStep == 4 -> getString(R.string.btn_gobiz_login)
            else -> getString(R.string.wizard_next)
        }
    }
}
