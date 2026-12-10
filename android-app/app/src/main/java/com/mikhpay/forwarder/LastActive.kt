package com.mikhpay.forwarder

import android.content.Context
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/**
 * Indikator "Terakhir aktif" (K3): stempel waktu terakhir listener menerima /
 * meneruskan notifikasi, atau MainActivity dibuka. Disimpan di
 * SharedPreferences biasa (bukan rahasia) agar layar utama bisa menunjukkan
 * apakah aplikasi masih hidup setelah HP restart — tanpa foreground service.
 */
object LastActive {

    const val KEY_LAST_ACTIVE_TIME = "last_active_time"
    const val KEY_LAST_BOOT_TIME = "last_boot_time"
    private const val PREFS_NAME = "MikhPaySettings"

    fun record(context: Context) {
        context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
            .edit().putLong(KEY_LAST_ACTIVE_TIME, System.currentTimeMillis()).apply()
    }

    fun getLastActive(context: Context): Long =
        context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
            .getLong(KEY_LAST_ACTIVE_TIME, 0L)

    fun getLastBoot(context: Context): Long =
        context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
            .getLong(KEY_LAST_BOOT_TIME, 0L)

    /** Format "dd/MM HH:mm", atau "Belum pernah" bila belum ada aktivitas tercatat. */
    fun format(timestamp: Long): String {
        if (timestamp <= 0L) return "Belum pernah"
        return SimpleDateFormat("dd/MM HH:mm", Locale.getDefault()).format(Date(timestamp))
    }
}
