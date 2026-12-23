plugins {
    id("com.android.application")
}

android {
    namespace = "com.holin.zaixia"
    compileSdk = 35

    defaultConfig {
        applicationId = "com.holin.zaixia"
        minSdk = 24
        targetSdk = 34
        versionCode = 23
        versionName = "1.3.10"
        ndk {
            // 正式包只发 arm64（内核 56MB，多一个 ABI 就翻倍）。
            // 本地跑模拟器验证时用 -Pabis=x86_64 单独出一份测试包，正式包不受影响。
            val abis = (project.findProperty("abis") as String?)?.split(",")
                ?: listOf("arm64-v8a")
            abiFilters += abis
        }
    }

    signingConfigs {
        create("release") {
            storeFile = file("../zaixia-release.jks")
            storePassword = "zaixia2026"
            keyAlias = "zaixia"
            keyPassword = "zaixia2026"
        }
    }

    buildTypes {
        release {
            isMinifyEnabled = false
            isShrinkResources = false
            signingConfig = signingConfigs.getByName("release")
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
        }
        debug {
            signingConfig = signingConfigs.getByName("release")
        }
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }

    packaging {
        // 内核是一个 ELF 可执行文件，必须真实解压到 nativeLibraryDir 才能被 ProcessBuilder 拉起
        jniLibs {
            useLegacyPackaging = true
        }
        resources {
            excludes += setOf("META-INF/AL2.0", "META-INF/LGPL2.1", "META-INF/*.kotlin_module")
        }
    }

    buildFeatures {
        viewBinding = false
        buildConfig = true
    }
}

dependencies {
    implementation("androidx.appcompat:appcompat:1.7.0")
    implementation("androidx.core:core:1.13.1")
    implementation("com.google.android.material:material:1.12.0")
    implementation("androidx.recyclerview:recyclerview:1.3.2")
    implementation("androidx.constraintlayout:constraintlayout:2.1.4")
    implementation("androidx.swiperefreshlayout:swiperefreshlayout:1.1.0")
    implementation("androidx.media3:media3-exoplayer:1.4.1")
    // HLS 是独立模块：media3-exoplayer 本体只含渐进式与容器解析，不含 m3u8。
    // 不加这一个，在线影视点开就是黑屏，且不报错。
    implementation("androidx.media3:media3-exoplayer-hls:1.4.1")
    implementation("androidx.media3:media3-ui:1.4.1")
    implementation("androidx.media3:media3-datasource:1.4.1")
}
