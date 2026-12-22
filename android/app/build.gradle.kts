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
        versionCode = 19
        versionName = "1.3.6"
        ndk {
            // 正式包只发 arm64（内核 56MB，多一个 ABI 就翻倍）。
            // 本地跑模拟器验证时用 -Pabis=x86_64 单独出一份测试包，正式包不受影响。
            val abis = (project.findProperty("abis") as String?)?.split(",")
                ?: listOf("arm64-v8a")
            abiFilters += abis
        }
    }

    signingConfigs {
        // 签名文件与口令不进仓库：本地放 ../keystore.jks，或在环境变量里给。
        // 没配也不影响 gradle sync 与 debug 编译，只是产不出可上架的包。
        create("release") {
            val ks = System.getenv("ZX_KEYSTORE") ?: ""
            if (ks.isNotEmpty()) {
                storeFile = file(ks)
                storePassword = System.getenv("ZX_STORE_PASS")
                keyAlias = System.getenv("ZX_KEY_ALIAS")
                keyPassword = System.getenv("ZX_KEY_PASS")
            }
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
            // 调试包用 debug 签名，别再挂 release 密钥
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
