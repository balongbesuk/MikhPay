package com.mikhpay.forwarder

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.os.Handler
import android.os.Looper
import android.util.Log
import java.util.concurrent.atomic.AtomicBoolean

/**
 * Pemeriksaan berkala token GoPay dari alarm per jam.
 *
 * Alarm inexact per jam (dijadwalkan GobizTokenManager.scheduleRefreshReminderCheck
 * saat aplikasi dibuka dan saat boot) membangunkan receiver ini walau proses
 * aplikasi sudah dimatikan penghemat baterai.
 *
 * Receiver ini sekarang MENCOBA silent refresh dulu, bukan hanya mengingatkan:
 * jalur refresh berkala lain (Handler per jam di MikhPayListenerService) mati
 * bersama proses/service-nya, jadi semalaman tidak ada percobaan refresh sama
 * sekali dan yang muncul hanya notifikasi pengingat — padahal alarmnya sendiri
 * terbukti jalan. checkAndSilentRefresh sudah menjaga interval 6 jam, jadi
 * percobaan dari alarm per jam tidak akan refresh lebih sering dari jadwal.
 *
 * goAsync() menahan proses selama refresh berjalan (polling cookie maks.
 * ~24 detik + upload); batas broadcast latar belakang Android umumnya
 * 30–60 detik. Pengaman 45 detik memastikan PendingResult selalu di-finish
 * walau callback refresh tidak pernah datang (mis. race isRefreshing).
 *
 * Bila refresh gagal / belum waktunya, pemeriksaan pengingat lama tetap jalan:
 * notifikasi hanya muncul bila refresh sukses terakhir sudah > 7 jam.
 *
 * Receiver TIDAK diekspor (exported=false di manifest): hanya alarm aplikasi
 * sendiri yang bisa memicunya.
 */
class RefreshReminderReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        Log.d("MikhPayRefreshReminder", "Pemeriksaan berkala token GoPay dari alarm.")
        // Pastikan jadwal berikutnya tetap terpasang (mis. sesudah alarm
        // dibersihkan sistem); penjadwalan bersifat idempoten.
        GobizTokenManager.scheduleRefreshReminderCheck(context)

        val pendingResult = goAsync()
        val finished = AtomicBoolean(false)
        fun finishOnce() {
            if (finished.compareAndSet(false, true)) {
                pendingResult.finish()
            }
        }
        // Pengaman: jangan pernah menggantung PendingResult.
        Handler(Looper.getMainLooper()).postDelayed({ finishOnce() }, 45_000L)

        try {
            GobizTokenManager.checkAndSilentRefresh(context) { success, _ ->
                if (!success) {
                    // Refresh gagal atau belum waktunya: pengingat lama
                    // memutuskan sendiri perlu notifikasi atau tidak (> 7 jam).
                    GobizTokenManager.checkRefreshReminder(context)
                }
                finishOnce()
            }
        } catch (e: Exception) {
            Log.e("MikhPayRefreshReminder", "Gagal memulai silent refresh dari alarm: ${e.message}")
            GobizTokenManager.checkRefreshReminder(context)
            finishOnce()
        }
    }
}
