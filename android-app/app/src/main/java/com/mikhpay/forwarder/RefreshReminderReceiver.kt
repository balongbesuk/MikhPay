package com.mikhpay.forwarder

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.util.Log

/**
 * Pemeriksaan berkala pengingat refresh token GoPay.
 *
 * Alarm inexact per jam (dijadwalkan GobizTokenManager.scheduleRefreshReminderCheck
 * saat aplikasi dibuka dan saat boot) membangunkan receiver ini walau proses
 * aplikasi sudah dimatikan penghemat baterai. Receiver hanya memeriksa umur
 * refresh sukses terakhir: bila sudah lewat jadwal secara berarti, tampilkan
 * notifikasi pengingat membuka aplikasi — membuka aplikasi memicu silent
 * refresh tanpa login selama sesi GoBiz masih hidup.
 *
 * Receiver TIDAK diekspor (exported=false di manifest): hanya alarm aplikasi
 * sendiri yang bisa memicunya.
 */
class RefreshReminderReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        Log.d("MikhPayRefreshReminder", "Pemeriksaan berkala pengingat refresh token.")
        GobizTokenManager.checkRefreshReminder(context)
        // Pastikan jadwal berikutnya tetap terpasang (mis. sesudah alarm
        // dibersihkan sistem); penjadwalan bersifat idempoten.
        GobizTokenManager.scheduleRefreshReminderCheck(context)
    }
}
