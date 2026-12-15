package com.mikhpay.forwarder

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent

/**
 * Sisa versi lama (alarm refresh pasif). Token kini diurus server, jadi
 * receiver ini tidak lagi didaftarkan di manifest dan tidak melakukan
 * apa-apa selain membersihkan alarm/notifikasi lama bila somehow terpanggil.
 * File dipertahankan karena jalur push snapshot tidak mendukung penghapusan.
 */
class RefreshReminderReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        GobizTokenManager.cleanupLegacyPassiveRefresh(context)
    }
}
