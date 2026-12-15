package com.mikhpay.forwarder

import android.app.AlarmManager
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.webkit.CookieManager
import android.webkit.WebView
import org.json.JSONObject
import java.util.regex.Pattern

/**
 * Pendukung login GoBiz darurat: allowlist host portal, ekstraksi token
 * sesudah login manual, dan alamat API server.
 *
 * Refresh token kini diurus server (refresh aktif terbukti berulang
 * 2026-12-15), jadi aplikasi TIDAK lagi menjalankan refresh pasif,
 * alarm pengingat, atau notifikasi token mati. Sesi GoBiz di HP mati
 * tidak berpengaruh selama token server aktif; login manual hanya
 * perlu bila server memperingatkan token benar-benar mati.
 */
object GobizTokenManager {

    const val PREFS_NAME = "MikhPaySettings"
    const val KEY_LAST_REFRESH_TIME = "last_gobiz_refresh_time"
    const val KEY_GOBIZ_SESSION_ACTIVE = "gobiz_session_active"
    const val GOBIZ_PORTAL_URL = "https://portal.gofoodmerchant.co.id/"
    const val GOBIZ_USER_AGENT = "Mozilla/5.0 (Linux; Android 12; Mobile) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Mobile Safari/537.36"

    // ID lama notifikasi/alarm refresh pasif, hanya untuk dibersihkan
    // sekali saat upgrade agar tidak ada sisa yang membangunkan aplikasi.
    private const val LEGACY_TOKEN_DEAD_NOTIFICATION_ID = 1001
    private const val LEGACY_REFRESH_REMINDER_NOTIFICATION_ID = 1002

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

    /**
     * Bersihkan sisa refresh pasif versi lama: batalkan alarm per jam dan
     * hapus notifikasi token mati/pengingat yang mungkin masih tampil.
     * Idempoten dan aman dipanggil tiap aplikasi dibuka/boot.
     */
    fun cleanupLegacyPassiveRefresh(context: Context) {
        try {
            val alarmManager = context.getSystemService(Context.ALARM_SERVICE) as AlarmManager
            val intent = Intent().setClassName(
                context.packageName,
                "com.mikhpay.forwarder.RefreshReminderReceiver"
            )
            val pendingIntent = PendingIntent.getBroadcast(
                context,
                LEGACY_REFRESH_REMINDER_NOTIFICATION_ID,
                intent,
                PendingIntent.FLAG_NO_CREATE or PendingIntent.FLAG_IMMUTABLE
            )
            if (pendingIntent != null) {
                alarmManager.cancel(pendingIntent)
                pendingIntent.cancel()
            }
        } catch (_: Exception) {
            // Alarm lama mungkin sudah tidak ada; jangan ganggu alur aplikasi.
        }
        try {
            val notificationManager =
                context.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
            notificationManager.cancel(LEGACY_TOKEN_DEAD_NOTIFICATION_ID)
            notificationManager.cancel(LEGACY_REFRESH_REMINDER_NOTIFICATION_ID)
        } catch (_: Exception) {
            // Notifikasi lama mungkin sudah tidak ada.
        }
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
