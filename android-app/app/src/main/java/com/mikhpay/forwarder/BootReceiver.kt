package com.mikhpay.forwarder

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.util.Log

class BootReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val action = intent.action
        if (action == Intent.ACTION_BOOT_COMPLETED || action == "android.intent.action.QUICKBOOT_POWERON") {
            // Sengaja TIDAK meluncurkan MainActivity (K3):
            // - Sejak Android 10, peluncuran Activity dari background (termasuk dari
            //   BOOT_COMPLETED) dibatasi sistem dan dalam banyak kasus gagal diam-diam.
            // - Bila berhasil di HP lama, UI aplikasi tiba-tiba muncul sendiri di depan
            //   pengguna setiap kali HP dinyalakan — mengganggu.
            // - Yang menghidupkan listener adalah sistem via izin Notification Listener,
            //   bukan MainActivity — jadi tidak ada yang perlu dijalankan di sini.
            // Yang dilakukan receiver ini hanya mencatat waktu boot, agar layar utama
            // bisa mengingatkan operator memeriksa status setelah restart.
            Log.d("MikhPayBoot", "Boot selesai. Listener diaktifkan sistem via izin Notification Listener; buka aplikasi sekali untuk memastikan status hijau.")
            context.getSharedPreferences("MikhPaySettings", Context.MODE_PRIVATE)
                .edit().putLong(LastActive.KEY_LAST_BOOT_TIME, System.currentTimeMillis()).apply()
            // Pasang lagi pemeriksaan berkala pengingat refresh token
            // (alarm hilang sesudah restart). Alarm tidak eksak per jam;
            // pengingat hanya tampil bila refresh sudah lewat jadwal.
            GobizTokenManager.scheduleRefreshReminderCheck(context)
        }
    }
}
