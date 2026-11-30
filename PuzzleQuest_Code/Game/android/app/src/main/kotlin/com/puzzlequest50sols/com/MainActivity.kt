package com.puzzlequest50sols.com

import android.Manifest
import android.app.NotificationManager
import android.app.WallpaperManager
import android.content.Context
import android.content.pm.PackageManager
import android.graphics.BitmapFactory
import android.os.Build
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

class MainActivity : FlutterActivity() {
    private val notificationPermissionCode = 5187
    private var pendingNotificationResult: MethodChannel.Result? = null

    private fun notificationsEnabled(): Boolean {
        val manager = getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        return manager.areNotificationsEnabled()
    }

    override fun onRequestPermissionsResult(
        requestCode: Int, permissions: Array<out String>, grantResults: IntArray
    ) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        if (requestCode == notificationPermissionCode) {
            pendingNotificationResult?.success(
                grantResults.isNotEmpty() &&
                    grantResults[0] == PackageManager.PERMISSION_GRANTED &&
                    notificationsEnabled()
            )
            pendingNotificationResult = null
        }
    }

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "puzzlequest/notifications")
            .setMethodCallHandler { call, result ->
                when (call.method) {
                    "status" -> result.success(notificationsEnabled())
                    "request" -> {
                        if (Build.VERSION.SDK_INT < 33 || notificationsEnabled()) {
                            result.success(notificationsEnabled())
                        } else if (pendingNotificationResult != null) {
                            result.error("PERMISSION_BUSY", "Permission request is already in progress", null)
                        } else {
                            pendingNotificationResult = result
                            requestPermissions(
                                arrayOf(Manifest.permission.POST_NOTIFICATIONS),
                                notificationPermissionCode
                            )
                        }
                    }
                    else -> result.notImplemented()
                }
            }
        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "puzzlequest/wallpaper")
            .setMethodCallHandler { call, result ->
                if (call.method != "setWallpaper") {
                    result.notImplemented()
                    return@setMethodCallHandler
                }
                val bytes = call.argument<ByteArray>("png")
                val target = call.argument<String>("target")
                if (bytes == null || bytes.isEmpty() || bytes.size > 20 * 1024 * 1024 ||
                    target !in listOf("home", "lock", "both")) {
                    result.error("INVALID_WALLPAPER", "Invalid wallpaper image or target", null)
                    return@setMethodCallHandler
                }
                Thread {
                    try {
                        val bitmap = BitmapFactory.decodeByteArray(bytes, 0, bytes.size)
                            ?: throw IllegalArgumentException("Invalid image")
                        val manager = WallpaperManager.getInstance(applicationContext)
                        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.N) {
                            val flags = when (target) {
                                "home" -> WallpaperManager.FLAG_SYSTEM
                                "lock" -> WallpaperManager.FLAG_LOCK
                                else -> WallpaperManager.FLAG_SYSTEM or WallpaperManager.FLAG_LOCK
                            }
                            manager.setBitmap(bitmap, null, true, flags)
                        } else {
                            manager.setBitmap(bitmap)
                        }
                        bitmap.recycle()
                        runOnUiThread { result.success(true) }
                    } catch (error: Exception) {
                        runOnUiThread { result.error("WALLPAPER_FAILED", error.message, null) }
                    }
                }.start()
            }
    }
}
