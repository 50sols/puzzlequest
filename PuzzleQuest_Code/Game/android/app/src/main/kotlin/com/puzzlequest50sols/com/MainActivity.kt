package com.puzzlequest50sols.com

import android.app.WallpaperManager
import android.graphics.BitmapFactory
import android.os.Build
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

class MainActivity : FlutterActivity() {
    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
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
