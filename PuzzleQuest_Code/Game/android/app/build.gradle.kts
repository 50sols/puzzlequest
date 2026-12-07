plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
    id("dev.flutter.flutter-gradle-plugin")
    id("com.google.gms.google-services") apply false
}
// Firebase remains opt-in and only enabled when its verified configuration is present.
val googleServicesConfig = file("google-services.json")
if (googleServicesConfig.isFile) {
    apply(plugin = "com.google.gms.google-services")
}
// Production signing is opt-in. QA and diagnostic APKs retain their existing
// isolated package IDs and signing behavior.
val playStoreRelease = providers.gradleProperty("playStoreRelease").orNull == "true"
val qaRelease = providers.gradleProperty("localTestRelease").orNull == "true"
val diagnosticRelease = providers.gradleProperty("originalFirebaseDiagnostic").orNull == "true"
check(!playStoreRelease || (!qaRelease && !diagnosticRelease)) {
    "Play Store signing cannot be combined with QA/diagnostic build flags"
}

android {
    namespace = "com.puzzlequest50sols.com"
    compileSdk = if (playStoreRelease) 36 else flutter.compileSdkVersion
    ndkVersion = flutter.ndkVersion
    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    defaultConfig {
        applicationId = "com.puzzlequest50sols.com"
        minSdk = 24
        targetSdk = if (playStoreRelease) 36 else flutter.targetSdkVersion
        versionCode = flutter.versionCode
        versionName = flutter.versionName
        // Google sample App ID for QA; publisher Android App ID for
        // signed production. This is a native compile-time identifier.
        manifestPlaceholders["ADMOB_APP_ID"] =
            if (providers.gradleProperty("localTestRelease").orNull == "true" ||
                providers.gradleProperty("originalFirebaseDiagnostic").orNull == "true")
                "ca-app-pub-3940256099942544~3347511713"
            else "ca-app-pub-3218037275900725~5247785686"
    }
    signingConfigs {
        if (playStoreRelease) {
            create("playUpload") {
                val location = providers.environmentVariable("ANDROID_KEYSTORE_PATH").orNull
                    ?: error("Missing ANDROID_KEYSTORE_PATH for Play upload signing")
                val uploadFile = file(location)
                check(uploadFile.isFile) { "Play upload keystore is missing" }
                storeFile = uploadFile
                storePassword = providers.environmentVariable("ANDROID_KEYSTORE_PASSWORD").orNull
                    ?: error("Missing ANDROID_KEYSTORE_PASSWORD")
                keyAlias = providers.environmentVariable("ANDROID_KEY_ALIAS").orNull
                    ?: error("Missing ANDROID_KEY_ALIAS")
                keyPassword = providers.environmentVariable("ANDROID_KEY_PASSWORD").orNull
                    ?: error("Missing ANDROID_KEY_PASSWORD")
            }
        }
    }
    buildTypes {
        getByName("release") {
            // Opt-in, installable release-mode builds for physical-device QA.
            // Production builds still require the publisher's signing setup.
            if (playStoreRelease) {
                signingConfig = signingConfigs.getByName("playUpload")
            } else if (qaRelease) {
                signingConfig = signingConfigs.getByName("debug")
                // Install QA alongside the Play Store build without replacing
                // its signature, player progress, or private storage.
                applicationIdSuffix = ".qa"
            } else if (diagnosticRelease) {
                // Owner-requested real Firebase diagnostic with ORIGINAL package
                // and ephemeral debug signing ONLY. This signature cannot replace
                // an existing Play Store installation; never publish as release.
                signingConfig = signingConfigs.getByName("debug")
            }
            // Signing credentials are provisioned by the publisher/CI only.
            // No debug signing for production release.
            isMinifyEnabled = false
            // Resource shrinking requires code minification (R8).
            // Keep both disabled until a tested, signed release configuration exists.
            isShrinkResources = false
        }
    }
}
// Kotlin Gradle Plugin 2.3: configure the JVM target with compilerOptions.
kotlin {
    compilerOptions {
        jvmTarget.set(org.jetbrains.kotlin.gradle.dsl.JvmTarget.JVM_17)
    }
}

flutter { source = "../.." }
