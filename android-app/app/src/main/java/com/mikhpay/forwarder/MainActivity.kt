package com.mikhpay.forwarder

import android.Manifest
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.view.View
import android.widget.Button
import android.widget.EditText
import android.widget.TextView
import android.widget.Toast
import androidx.appcompat.app.AlertDialog
import androidx.appcompat.app.AppCompatActivity
import androidx.core.app.ActivityCompat
import androidx.core.content.ContextCompat
import okhttp3.*
import okhttp3.MediaType.Companion.toMediaTypeOrNull
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONObject
import java.io.IOException

class MainActivity : AppCompatActivity() {

    private lateinit var statusDot: View
    private lateinit var statusText: TextView
    private lateinit var btnGrantPermission: Button
    private lateinit var batteryStatusDot: View
    private lateinit var batteryStatusText: TextView
    private lateinit var btnIgnoreBattery: Button
    private lateinit var inputWebhookUrl: EditText
    private lateinit var inputApiKey: EditText
    private lateinit var inputCustomRegex: EditText
    private lateinit var inputPackageWhitelist: EditText
    private lateinit var btnSave: Button
    private lateinit var btnTest: Button
    private lateinit var btnSimulateNotif: Button
    private lateinit var btnClearLogs: Button
    private lateinit var logsContainer: android.widget.LinearLayout
    private lateinit var btnGobizLogin: Button
    private lateinit var gopayStatusDot: View
    private lateinit var gopayStatusText: TextView
    private lateinit var btnQuickSyncToken: Button
    private lateinit var lastActiveText: TextView
    private lateinit var restartHintText: TextView
    private var cardNotifGuide: View? = null
    private lateinit var btnOpenAppSettings: Button
    private lateinit var btnRequestNotifPermission: Button

    companion object {
        private const val REQUEST_POST_NOTIFICATIONS = 101
        private const val KEY_NOTIF_PERMISSION_ASKED = "notif_permission_asked"
    }

    override fun onCreate(savedInstanceState: Bundle?) {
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
        inputPackageWhitelist = findViewById(R.id.input_package_whitelist)
        btnSave = findViewById(R.id.btn_save)
        btnTest = findViewById(R.id.btn_test)
        batteryStatusDot = findViewById(R.id.battery_status_dot)
        batteryStatusText = findViewById(R.id.battery_status_text)
        btnIgnoreBattery = findViewById(R.id.btn_ignore_battery)
        inputCustomRegex = findViewById(R.id.input_custom_regex)
        logsContainer = findViewById(R.id.logs_container)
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
            btnGobizLogin.performClick()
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
            Toast.makeText(this, "Peringatan: penyimpanan terenkripsi gagal di HP ini — API Key masih tersimpan tanpa enkripsi.", Toast.LENGTH_LONG).show()
        }

        // K2: izin POST_NOTIFICATIONS — jelaskan dulu (dialog), minta sekali saja.
        maybeRequestNotificationPermission()

        // Load Saved Configuration
        val sharedPref = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        val savedUrl = sharedPref.getString("webhook_url", "")
        val savedKey = SecurePrefs.getApiKey(this)
        val savedRegex = sharedPref.getString("custom_regex", "")
        // Default whitelist with standard payment and banking apps for user convenience
        val defaultWhitelist = "com.gojek.gopaymerchant, com.sg.gobiz, id.dana, ovo.id, com.shopee.partner, id.co.bca.mobile, mobi.winpay.merchant, com.mikhpay.forwarder"
        val savedWhitelist = sharedPref.getString("package_whitelist", defaultWhitelist)

        inputWebhookUrl.setText(savedUrl)
        inputApiKey.setText(savedKey)
        inputCustomRegex.setText(savedRegex)
        inputPackageWhitelist.setText(savedWhitelist)

        // Save Settings Trigger
        btnSave.setOnClickListener {
            val url = inputWebhookUrl.text.toString().trim()
            val key = inputApiKey.text.toString().trim()
            val regex = inputCustomRegex.text.toString().trim()
            val whitelist = inputPackageWhitelist.text.toString().trim()

            if (url.isEmpty()) {
                inputWebhookUrl.error = "Webhook URL is required"
                return@setOnClickListener
            }

            // K-03: tolak http ke host publik & URL tidak valid; http privat hanya
            // dengan peringatan eksplisit.
            when (UrlPolicy.classify(url)) {
                UrlPolicy.Verdict.INVALID -> {
                    inputWebhookUrl.error = "URL tidak valid — pakai https:// atau http:// dengan alamat lengkap"
                    return@setOnClickListener
                }
                UrlPolicy.Verdict.BLOCKED_PUBLIC_HTTP -> {
                    inputWebhookUrl.error = "http:// ke server publik ditolak — token akan terkirim tanpa enkripsi. Pakai https:// atau IP lokal (192.168.x.x)"
                    return@setOnClickListener
                }
                UrlPolicy.Verdict.HTTP_PRIVATE -> {
                    Toast.makeText(this, "Peringatan: Webhook memakai http:// tanpa enkripsi (hanya diizinkan untuk server lokal).", Toast.LENGTH_LONG).show()
                }
                UrlPolicy.Verdict.HTTPS -> {}
            }

            with(sharedPref.edit()) {
                putString("webhook_url", url)
                putString("custom_regex", regex)
                putString("package_whitelist", whitelist)
                apply()
            }
            // K-01: API key hanya ke penyimpanan terenkripsi — tidak pernah ke plaintext.
            val keySaved = SecurePrefs.putApiKey(this, key)
            if (keySaved) {
                Toast.makeText(this, "Settings saved successfully", Toast.LENGTH_SHORT).show()
            } else {
                Toast.makeText(this, "Pengaturan tersimpan, TETAPI API Key tidak tersimpan: penyimpanan terenkripsi gagal di HP ini.", Toast.LENGTH_LONG).show()
            }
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
                    Toast.makeText(this, "Please disable battery optimization manually in system settings", Toast.LENGTH_LONG).show()
                }
            }
        }

        // Test Webhook Trigger
        btnTest.setOnClickListener {
            val url = inputWebhookUrl.text.toString().trim()
            // Kunci yang diketik (belum tentu tersimpan) — hanya dipakai sekali untuk tes ini,
            // tidak ditulis ke mana pun; penyimpanan tetap lewat SecurePrefs saat Save.
            val key = inputApiKey.text.toString().trim()
            if (url.isEmpty()) {
                inputWebhookUrl.error = "Webhook URL is required to test"
                return@setOnClickListener
            }
            if (!UrlPolicy.isAllowed(url)) {
                inputWebhookUrl.error = "Webhook URL memakai http:// ke server publik — tes dibatalkan. Pakai https:// atau IP lokal (192.168.x.x)"
                return@setOnClickListener
            }
            // K1: tes mengirim angka PALSU ke endpoint produksi — minta konfirmasi jujur dulu.
            AlertDialog.Builder(this)
                .setTitle("Tes Webhook")
                .setMessage("Tes ini mengirim angka PALSU (Rp 12.345) ke endpoint produksi. Hanya aman bila server menolak/mengabaikan payload tes — server MikhPay mengenali nominal 12345 sebagai tes dan tidak membuat voucher, tetapi payload tes tetap tercatat di log server. Lanjutkan?")
                .setPositiveButton("Kirim Tes") { _, _ ->
                    testWebhookConnection(url, key)
                }
                .setNegativeButton("Batal", null)
                .show()
        }

        // Simulate Notification Trigger
        btnSimulateNotif.setOnClickListener {
            // K2: bila izin notifikasi ditolak, tampilkan kartu panduan — bukan diam.
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
                ContextCompat.checkSelfPermission(this, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
            ) {
                cardNotifGuide?.visibility = View.VISIBLE
                Toast.makeText(this, "Izin notifikasi belum diizinkan — ikuti panduan di atas untuk mengaktifkannya.", Toast.LENGTH_LONG).show()
                return@setOnClickListener
            }
            // K1: konfirmasi dulu — ini hanya tes, tidak ada uang yang berpindah.
            AlertDialog.Builder(this)
                .setTitle("Simulasi Notifikasi")
                .setMessage("Ini hanya tes. Tidak ada uang yang berpindah. Notifikasi tiruan Rp 25.045 akan muncul dengan tanda [SIMULASI] dan TIDAK diteruskan ke server.")
                .setPositiveButton("Lanjutkan Tes") { _, _ ->
                    simulateTestNotification()
                }
                .setNegativeButton("Batal", null)
                .show()
        }

        // Clear Logs Trigger
        btnClearLogs.setOnClickListener {
            sharedPref.edit().putString("notification_logs", "[]").apply()
            populateLogs()
            Toast.makeText(this, "Riwayat log dihapus", Toast.LENGTH_SHORT).show()
        }

        // GoBiz 1-Click Login & Auto-Sync Token Trigger
        btnGobizLogin.setOnClickListener {
            val url = inputWebhookUrl.text.toString().trim()
            val key = inputApiKey.text.toString().trim()

            if (url.isEmpty()) {
                inputWebhookUrl.error = "Simpan Webhook URL terlebih dahulu"
                Toast.makeText(this, "Silakan isi dan simpan Webhook URL terlebih dahulu.", Toast.LENGTH_SHORT).show()
                return@setOnClickListener
            }

            // K-03: jangan buka login GoBiz bila token akan dikirim lewat http publik.
            if (!UrlPolicy.isAllowed(url)) {
                inputWebhookUrl.error = "Webhook URL memakai http:// ke server publik — token GoBiz tidak boleh dikirim tanpa enkripsi. Pakai https:// atau IP lokal (192.168.x.x)"
                return@setOnClickListener
            }
            if (UrlPolicy.isHttpPrivate(url)) {
                Toast.makeText(this, "Peringatan: token dikirim lewat http:// tanpa enkripsi (server lokal).", Toast.LENGTH_LONG).show()
            }

            // Auto-save settings first so GobizLoginActivity has latest config
            with(sharedPref.edit()) {
                putString("webhook_url", url)
                putString("custom_regex", inputCustomRegex.text.toString().trim())
                putString("package_whitelist", inputPackageWhitelist.text.toString().trim())
                apply()
            }
            // K-01: API key hanya ke penyimpanan terenkripsi.
            if (!SecurePrefs.putApiKey(this, key)) {
                Toast.makeText(this, "API Key tidak tersimpan: penyimpanan terenkripsi gagal di HP ini.", Toast.LENGTH_LONG).show()
                return@setOnClickListener
            }

            val intent = Intent(this, GobizLoginActivity::class.java)
            startActivity(intent)
        }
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
            .setTitle("Izin Notifikasi")
            .setMessage("Aplikasi perlu izin notifikasi agar tombol tes bisa menampilkan pemberitahuan dan Anda bisa melihat hasil simulasi. Tanpa izin ini, simulasi tidak akan muncul di layar HP.")
            .setPositiveButton("Izinkan") { _, _ ->
                prefs.edit().putBoolean(KEY_NOTIF_PERMISSION_ASKED, true).apply()
                ActivityCompat.requestPermissions(this, arrayOf(Manifest.permission.POST_NOTIFICATIONS), REQUEST_POST_NOTIFICATIONS)
            }
            .setNegativeButton("Nanti") { _, _ ->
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
                Toast.makeText(this, "Izin notifikasi diizinkan.", Toast.LENGTH_SHORT).show()
            } else {
                cardNotifGuide?.visibility = View.VISIBLE
                Toast.makeText(this, "Izin notifikasi ditolak — ikuti panduan di layar utama untuk mengaktifkannya.", Toast.LENGTH_LONG).show()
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
            Toast.makeText(this, "Buka manual: Pengaturan HP → Aplikasi → MikhPay Forwarder → Notifikasi", Toast.LENGTH_LONG).show()
        }
    }

    override fun onResume() {
        super.onResume()
        updatePermissionStatus()
        updateBatteryStatus()
        updateLastActiveStatus()
        checkGopayTokenStatus()
        populateLogs()

        // K3: aplikasi dibuka = masih aktif. Dicatat SETELAH updateLastActiveStatus
        // agar angka yang tampil adalah aktivitas terakhir SEBELUM dibuka kali ini.
        LastActive.record(this)

        // Pengecekan otomatis silent refresh jika token sudah > 6 jam
        GobizTokenManager.checkAndSilentRefresh(this) { success, _ ->
            if (success) {
                runOnUiThread {
                    checkGopayTokenStatus()
                }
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
            restartHintText.text = "Setelah restart HP, buka aplikasi sekali untuk memastikan status hijau."
        }
    }

    private fun updatePermissionStatus() {
        if (isNotificationServiceEnabled()) {
            statusDot.setBackgroundResource(R.drawable.circle_green)
            statusText.text = "Notification Access Enabled"
            statusText.setTextColor(resources.getColor(R.color.primary_color, null))
            btnGrantPermission.visibility = View.GONE
        } else {
            statusDot.setBackgroundResource(R.drawable.circle_red)
            statusText.text = "Notification Access Disabled"
            statusText.setTextColor(resources.getColor(R.color.teal_700, null))
            btnGrantPermission.visibility = View.VISIBLE
        }
    }

    private fun updateBatteryStatus() {
        val pm = getSystemService(Context.POWER_SERVICE) as android.os.PowerManager
        if (pm.isIgnoringBatteryOptimizations(packageName)) {
            batteryStatusDot.setBackgroundResource(R.drawable.circle_green)
            batteryStatusText.text = "Battery Saver: Ignored (Stable)"
            batteryStatusText.setTextColor(resources.getColor(R.color.primary_color, null))
            btnIgnoreBattery.visibility = View.GONE
        } else {
            batteryStatusDot.setBackgroundResource(R.drawable.circle_red)
            batteryStatusText.text = "Battery Saver: Optimizing (Unstable)"
            batteryStatusText.setTextColor(resources.getColor(R.color.teal_700, null))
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
            Toast.makeText(this, "Tes dibatalkan: Webhook URL memakai http:// ke server publik.", Toast.LENGTH_LONG).show()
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
        val request = Request.Builder()
            .url(url)
            .post(requestBody)
            .build()

        Toast.makeText(this, "Testing connection...", Toast.LENGTH_SHORT).show()

        client.newCall(request).enqueue(object : Callback {
            override fun onFailure(call: Call, e: IOException) {
                runOnUiThread {
                    Toast.makeText(this@MainActivity, "Connection Failed: ${e.message}", Toast.LENGTH_LONG).show()
                }
            }

            override fun onResponse(call: Call, response: Response) {
                val body = response.body?.string() ?: ""
                runOnUiThread {
                    if (response.isSuccessful) {
                        Toast.makeText(this@MainActivity, "Test Success! Server Response: $body", Toast.LENGTH_LONG).show()
                    } else {
                        Toast.makeText(this@MainActivity, "Server Error (${response.code}): $body", Toast.LENGTH_LONG).show()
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
        Toast.makeText(this, "Simulasi ditampilkan (ditandai [SIMULASI], tidak diteruskan ke server).", Toast.LENGTH_LONG).show()
    }

    private fun populateLogs() {
        logsContainer.removeAllViews()
        val sharedPref = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        val logsStr = sharedPref.getString("notification_logs", "[]") ?: "[]"
        try {
            val jsonArray = org.json.JSONArray(logsStr)
            if (jsonArray.length() == 0) {
                val emptyTv = TextView(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(android.widget.LinearLayout.LayoutParams.MATCH_PARENT, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT)
                    text = "Belum ada riwayat notifikasi terkirim."
                    setTextColor(android.graphics.Color.parseColor("#666666"))
                    textSize = 14f
                    gravity = android.view.Gravity.CENTER
                    setPadding(0, 24, 0, 24)
                }
                logsContainer.addView(emptyTv)
                return
            }

            for (i in 0 until jsonArray.length()) {
                val log = jsonArray.getJSONObject(i)
                val status = log.optString("status", "")
                val sender = log.optString("sender", "").substringAfterLast(".")
                val amount = log.optString("amount", "")
                val message = log.optString("message", "")
                val timestamp = log.optLong("timestamp", 0)

                val timeStr = android.text.format.DateFormat.format("HH:mm:ss", timestamp).toString()

                val row = android.widget.LinearLayout(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(android.widget.LinearLayout.LayoutParams.MATCH_PARENT, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT).apply {
                        setMargins(0, 0, 0, 12)
                    }
                    orientation = android.widget.LinearLayout.VERTICAL
                    setPadding(16, 16, 16, 16)
                    setBackgroundResource(R.drawable.edittext_background)
                }

                val header = android.widget.LinearLayout(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(android.widget.LinearLayout.LayoutParams.MATCH_PARENT, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT)
                    orientation = android.widget.LinearLayout.HORIZONTAL
                }

                val senderTv = TextView(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(0, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT, 1f)
                    text = "${sender.uppercase()} - Rp $amount"
                    setTextColor(android.graphics.Color.WHITE)
                    textSize = 13f
                    setTypeface(null, android.graphics.Typeface.BOLD)
                }

                val statusTv = TextView(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(android.widget.LinearLayout.LayoutParams.WRAP_CONTENT, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT)
                    text = status
                    textSize = 11f
                    setTypeface(null, android.graphics.Typeface.BOLD)
                    setPadding(12, 4, 12, 4)
                    if (status == "SUCCESS") {
                        setTextColor(android.graphics.Color.parseColor("#10b981"))
                    } else if (status == "SIMULASI") {
                        setTextColor(android.graphics.Color.parseColor("#0ea5e9"))
                    } else {
                        setTextColor(android.graphics.Color.parseColor("#ef4444"))
                    }
                }

                header.addView(senderTv)
                header.addView(statusTv)

                val detail = TextView(this).apply {
                    layoutParams = android.widget.LinearLayout.LayoutParams(android.widget.LinearLayout.LayoutParams.MATCH_PARENT, android.widget.LinearLayout.LayoutParams.WRAP_CONTENT).apply {
                        setMargins(0, 6, 0, 0)
                    }
                    text = "[$timeStr] $message"
                    setTextColor(android.graphics.Color.parseColor("#888888"))
                    textSize = 12f
                }

                row.addView(header)
                row.addView(detail)
                logsContainer.addView(row)
            }
        } catch (e: Exception) {
            e.printStackTrace()
        }
    }

    private fun checkGopayTokenStatus() {
        val sharedPref = getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
        val webhookUrl = sharedPref.getString("webhook_url", "") ?: ""
        val apiKey = SecurePrefs.getApiKey(this)

        if (webhookUrl.isEmpty()) {
            gopayStatusDot.setBackgroundResource(R.drawable.circle_red)
            gopayStatusText.text = "GoPay Token: Webhook URL belum diatur"
            gopayStatusText.setTextColor(android.graphics.Color.parseColor("#888888"))
            btnQuickSyncToken.visibility = View.GONE
            return
        }

        // K-03: jangan kirim API key ke http publik, bahkan untuk cek status.
        if (!UrlPolicy.isAllowed(webhookUrl)) {
            gopayStatusDot.setBackgroundResource(R.drawable.circle_red)
            gopayStatusText.text = "GoPay Token: URL diblokir (http:// publik tidak diizinkan)"
            gopayStatusText.setTextColor(android.graphics.Color.parseColor("#ef4444"))
            btnQuickSyncToken.visibility = View.GONE
            return
        }

        val base = GobizTokenManager.resolveApiUrl(webhookUrl, "gopay_status")
        val statusUrl = "$base&api_key=${java.net.URLEncoder.encode(apiKey, "UTF-8")}"

        val client = OkHttpClient.Builder().build()
        val request = Request.Builder()
            .url(statusUrl)
            .addHeader("X-API-Key", apiKey)
            .get()
            .build()

        client.newCall(request).enqueue(object : Callback {
            override fun onFailure(call: Call, e: IOException) {
                runOnUiThread {
                    gopayStatusDot.setBackgroundResource(R.drawable.circle_red)
                    gopayStatusText.text = "GoPay Token: Server Offline"
                    gopayStatusText.setTextColor(android.graphics.Color.parseColor("#888888"))
                    btnQuickSyncToken.visibility = View.GONE
                }
            }

            override fun onResponse(call: Call, response: Response) {
                val respBody = response.body?.string() ?: ""
                runOnUiThread {
                    if (response.isSuccessful) {
                        try {
                            val json = JSONObject(respBody)
                            val isConnected = json.optBoolean("is_connected", false)
                            val tokenStatus = json.optString("token_status", "active")
                            val merchantName = json.optString("merchant_name", "")

                            if (!isConnected) {
                                gopayStatusDot.setBackgroundResource(R.drawable.circle_red)
                                gopayStatusText.text = "GoPay Token: Belum Terhubung"
                                gopayStatusText.setTextColor(android.graphics.Color.parseColor("#ef4444"))
                                btnQuickSyncToken.visibility = View.VISIBLE
                            } else if (tokenStatus == "expired") {
                                gopayStatusDot.setBackgroundResource(R.drawable.circle_red)
                                gopayStatusText.text = "GoPay Token: Kedaluwarsa! Merefresh..."
                                gopayStatusText.setTextColor(android.graphics.Color.parseColor("#ef4444"))
                                btnQuickSyncToken.visibility = View.VISIBLE

                                // Coba silent auto-recovery jika sesi cookie di HP masih tersimpan
                                GobizTokenManager.checkAndSilentRefresh(this@MainActivity, force = true) { success, _ ->
                                    if (success) {
                                        runOnUiThread {
                                            checkGopayTokenStatus()
                                        }
                                    }
                                }
                            } else {
                                gopayStatusDot.setBackgroundResource(R.drawable.circle_green)
                                val lastRefresh = sharedPref.getLong(GobizTokenManager.KEY_LAST_REFRESH_TIME, 0L)
                                val refreshNote = if (lastRefresh > 0) {
                                    val sdf = java.text.SimpleDateFormat("dd/MM HH:mm", java.util.Locale.getDefault())
                                    " (Auto: ${sdf.format(java.util.Date(lastRefresh))})"
                                } else ""
                                val label = if (merchantName.isNotEmpty()) "GoPay: $merchantName$refreshNote" else "GoPay Token: Aktif$refreshNote"
                                gopayStatusText.text = label
                                gopayStatusText.setTextColor(android.graphics.Color.parseColor("#10b981"))
                                btnQuickSyncToken.visibility = View.GONE
                            }
                        } catch (e: Exception) {
                            // ignore parse errors
                        }
                    }
                }
            }
        })
    }
}
