package com.mikhpay.forwarder

import android.content.Context
import android.content.SharedPreferences
import android.util.Log
import androidx.security.crypto.EncryptedSharedPreferences
import androidx.security.crypto.MasterKey

/**
 * Penyimpanan terenkripsi untuk kredensial (K-01): token webhook QRIS,
 * API key admin, email GoBiz (bukan rahasia, tetapi data pribadi — hanya
 * untuk mengisi otomatis kolom email di halaman login GoBiz; password
 * GoBiz TIDAK PERNAH disimpan aplikasi), dan token akses GoBiz terakhir. Kunci enkripsi dipegang
 * Android Keystore (MasterKey
 * AES256_GCM); nilai disimpan di file "MikhPaySecure" terpisah dari
 * "MikhPaySettings" plaintext. Pengaturan non-rahasia (webhook_url, regex,
 * whitelist, log, status refresh) tetap di SharedPreferences biasa.
 *
 * MIGRASI (berjalan sekali, saat MainActivity dibuka / listener menerima
 * notifikasi): baca api_key + last_gobiz_access_token lama dari
 * "MikhPaySettings" plaintext, tulis ke encrypted prefs, lalu HAPUS keduanya
 * dari plaintext. Tandanya: flag secure_migration_done di plaintext prefs.
 *
 * BILA PEMBUATAN ENCRYPTED PREFS GAGAL (try/catch di encryptedPrefs(),
 * mis. Keystore perangkat rusak / tidak tersedia):
 * - TIDAK ADA fallback diam-diam ke plaintext: kredensial BARU tidak pernah
 *   ditulis ke plaintext (putApiKey()/putAdminApiKey()/putLastGobizToken()
 *   mengembalikan false
 *   dan MainActivity menampilkan pesan error, bukan menyimpan).
 * - Kredensial LAMA yang sudah ada di plaintext TIDAK dihapus — menghapusnya
 *   akan mematikan penerusan tanpa ada penyimpanan pengganti. Nilai lama itu
 *   masih bisa dibaca (getApiKey()/getLastGobizToken()) agar aplikasi tetap
 *   jalan seperti sebelum migrasi, TETAPI kegagalan dicatat di logcat dan
 *   MainActivity menampilkan peringatan Toast setiap kali dibuka, dan migrasi
 *   dicoba lagi saat aplikasi dibuka berikutnya.
 * - Token GoBiz hasil login/refresh yang baru tidak disimpan lokal bila
 *   enkripsi gagal (server sudah memegang token itu; salinan lokal hanya
 *   dipakai untuk perbandingan "token lama").
 */
object SecurePrefs {

    private const val TAG = "MikhPaySecurePrefs"

    const val LEGACY_PREFS_NAME = "MikhPaySettings"
    private const val ENCRYPTED_PREFS_NAME = "MikhPaySecure"
    const val KEY_API_KEY = "api_key"
    const val KEY_ADMIN_API_KEY = "admin_api_key"
    const val KEY_GOBIZ_EMAIL = "gobiz_email"
    const val KEY_LAST_GOBIZ_ACCESS_TOKEN = "last_gobiz_access_token"
    private const val KEY_MIGRATION_DONE = "secure_migration_done"

    @Volatile
    private var encryptedPrefs: SharedPreferences? = null

    @Volatile
    private var encryptionFailed = false

    /** true bila pembuatan encrypted prefs pernah gagal di proses ini. */
    fun isEncryptionFailed(): Boolean = encryptionFailed

    /**
     * Membuat (sekali per proses) EncryptedSharedPreferences. Mengembalikan null
     * bila gagal — pemanggil WAJIB menangani null, bukan fallback ke plaintext.
     */
    fun encryptedPrefs(context: Context): SharedPreferences? {
        encryptedPrefs?.let { return it }
        if (encryptionFailed) return null
        return try {
            val masterKey = MasterKey.Builder(context.applicationContext)
                .setKeyScheme(MasterKey.KeyScheme.AES256_GCM)
                .build()
            val prefs = EncryptedSharedPreferences.create(
                context.applicationContext,
                ENCRYPTED_PREFS_NAME,
                masterKey,
                EncryptedSharedPreferences.PrefKeyEncryptionScheme.AES256_SIV,
                EncryptedSharedPreferences.PrefValueEncryptionScheme.AES256_GCM
            )
            encryptedPrefs = prefs
            prefs
        } catch (e: Exception) {
            encryptionFailed = true
            Log.e(TAG, "EncryptedSharedPreferences gagal dibuat — kredensial TIDAK dipindah ke penyimpanan terenkripsi: ${e.message}")
            null
        }
    }

    /** Pindahkan kredensial lama dari plaintext ke encrypted, lalu hapus dari plaintext. Idempotent. */
    fun migrateIfNeeded(context: Context) {
        val legacy = context.getSharedPreferences(LEGACY_PREFS_NAME, Context.MODE_PRIVATE)
        if (legacy.getBoolean(KEY_MIGRATION_DONE, false)) return
        val legacyApiKey = legacy.getString(KEY_API_KEY, "") ?: ""
        val legacyToken = legacy.getString(KEY_LAST_GOBIZ_ACCESS_TOKEN, "") ?: ""
        if (legacyApiKey.isEmpty() && legacyToken.isEmpty()) {
            legacy.edit().putBoolean(KEY_MIGRATION_DONE, true).apply()
            return
        }
        val encrypted = encryptedPrefs(context)
        if (encrypted == null) {
            // Gagal: biarkan kredensial lama di plaintext (aplikasi tetap jalan),
            // jangan tulis apa pun, dan coba lagi saat aplikasi dibuka berikutnya.
            Log.e(TAG, "Migrasi kredensial ditunda: penyimpanan terenkripsi tidak tersedia.")
            return
        }
        with(encrypted.edit()) {
            if (legacyApiKey.isNotEmpty()) putString(KEY_API_KEY, legacyApiKey)
            if (legacyToken.isNotEmpty()) putString(KEY_LAST_GOBIZ_ACCESS_TOKEN, legacyToken)
            apply()
        }
        with(legacy.edit()) {
            remove(KEY_API_KEY)
            remove(KEY_LAST_GOBIZ_ACCESS_TOKEN)
            putBoolean(KEY_MIGRATION_DONE, true)
            apply()
        }
        Log.i(TAG, "Kredensial berhasil dipindah ke penyimpanan terenkripsi.")
    }

    /** true bila masih ada kredensial lama di plaintext (dipakai untuk peringatan saat enkripsi gagal). */
    fun hasLegacyCredentials(context: Context): Boolean {
        val legacy = context.getSharedPreferences(LEGACY_PREFS_NAME, Context.MODE_PRIVATE)
        return !(legacy.getString(KEY_API_KEY, "") ?: "").isEmpty() ||
            !(legacy.getString(KEY_LAST_GOBIZ_ACCESS_TOKEN, "") ?: "").isEmpty()
    }

    /** Baca API key: dari encrypted bila ada, kalau tidak dari nilai lama di plaintext. */
    fun getApiKey(context: Context): String {
        encryptedPrefs(context)?.getString(KEY_API_KEY, "")?.takeIf { it.isNotEmpty() }?.let { return it }
        return context.getSharedPreferences(LEGACY_PREFS_NAME, Context.MODE_PRIVATE)
            .getString(KEY_API_KEY, "") ?: ""
    }

    /** Simpan API key ke encrypted. false = enkripsi tidak tersedia, nilai TIDAK disimpan ke mana pun. */
    fun putApiKey(context: Context, value: String): Boolean {
        val encrypted = encryptedPrefs(context) ?: return false
        return try {
            with(encrypted.edit()) {
                putString(KEY_API_KEY, value)
                apply()
            }
            // Bersihkan sisa plaintext bila masih ada (mis. ditulis sebelum migrasi).
            context.getSharedPreferences(LEGACY_PREFS_NAME, Context.MODE_PRIVATE)
                .edit().remove(KEY_API_KEY).apply()
            true
        } catch (e: Exception) {
            Log.e(TAG, "Gagal menyimpan API Key terenkripsi: ${e.message}")
            false
        }
    }

    /**
     * Baca API key admin untuk endpoint api.php (update_gopay_token dan
     * gopay_status). Sejak H6 endpoint itu hanya menerima API key admin,
     * jadi TIDAK ada fallback ke token webhook: kolom admin yang belum diisi
     * mengembalikan string kosong agar pemanggil berhenti dengan pesan jelas,
     * bukan mengirim token webhook yang pasti ditolak server.
     */
    fun getAdminApiKey(context: Context): String {
        return encryptedPrefs(context)?.getString(KEY_ADMIN_API_KEY, "") ?: ""
    }

    /**
     * Simpan API key admin hanya ke encrypted. false = enkripsi tidak
     * tersedia, nilai TIDAK disimpan ke mana pun (termasuk plaintext).
     * Nilai lama di kolom pertama (token webhook) tidak disentuh.
     */
    fun putAdminApiKey(context: Context, value: String): Boolean {
        val encrypted = encryptedPrefs(context) ?: return false
        return try {
            with(encrypted.edit()) {
                putString(KEY_ADMIN_API_KEY, value)
                apply()
            }
            // API key admin tidak pernah ditulis ke plaintext oleh aplikasi;
            // bersihkan sisa apa pun agar tidak ada salinan tak terenkripsi.
            context.getSharedPreferences(LEGACY_PREFS_NAME, Context.MODE_PRIVATE)
                .edit().remove(KEY_ADMIN_API_KEY).apply()
            true
        } catch (e: Exception) {
            Log.e(TAG, "Gagal menyimpan API Key Admin terenkripsi: ${e.message}")
            false
        }
    }

    /**
     * Baca email GoBiz untuk pre-fill kolom email di halaman login.
     * Kosong = pengguna belum mengisi kolom Email GoBiz di pengaturan;
     * login tetap manual seperti sebelumnya.
     */
    fun getGobizEmail(context: Context): String {
        return encryptedPrefs(context)?.getString(KEY_GOBIZ_EMAIL, "") ?: ""
    }

    /**
     * Simpan email GoBiz hanya ke encrypted. false = enkripsi tidak
     * tersedia, nilai TIDAK disimpan ke mana pun (termasuk plaintext).
     * Yang disimpan HANYA email — password GoBiz tidak pernah disimpan
     * atau diisi aplikasi; pengguna memilih login password/OTP sendiri.
     */
    fun putGobizEmail(context: Context, value: String): Boolean {
        val encrypted = encryptedPrefs(context) ?: return false
        return try {
            with(encrypted.edit()) {
                putString(KEY_GOBIZ_EMAIL, value)
                apply()
            }
            context.getSharedPreferences(LEGACY_PREFS_NAME, Context.MODE_PRIVATE)
                .edit().remove(KEY_GOBIZ_EMAIL).apply()
            true
        } catch (e: Exception) {
            Log.e(TAG, "Gagal menyimpan email GoBiz terenkripsi: ${e.message}")
            false
        }
    }

    /** Baca token akses GoBiz terakhir: dari encrypted bila ada, kalau tidak dari nilai lama di plaintext. */
    fun getLastGobizToken(context: Context): String {
        encryptedPrefs(context)?.getString(KEY_LAST_GOBIZ_ACCESS_TOKEN, "")?.takeIf { it.isNotEmpty() }?.let { return it }
        return context.getSharedPreferences(LEGACY_PREFS_NAME, Context.MODE_PRIVATE)
            .getString(KEY_LAST_GOBIZ_ACCESS_TOKEN, "") ?: ""
    }

    /** Simpan token akses GoBiz terakhir ke encrypted. false = enkripsi tidak tersedia, nilai TIDAK disimpan. */
    fun putLastGobizToken(context: Context, value: String): Boolean {
        val encrypted = encryptedPrefs(context) ?: return false
        return try {
            with(encrypted.edit()) {
                putString(KEY_LAST_GOBIZ_ACCESS_TOKEN, value)
                apply()
            }
            context.getSharedPreferences(LEGACY_PREFS_NAME, Context.MODE_PRIVATE)
                .edit().remove(KEY_LAST_GOBIZ_ACCESS_TOKEN).apply()
            true
        } catch (e: Exception) {
            Log.e(TAG, "Gagal menyimpan token GoBiz terenkripsi: ${e.message}")
            false
        }
    }
}
