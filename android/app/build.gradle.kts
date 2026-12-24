plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

android {
    namespace = "id.vibetool.kasir"
    compileSdk = 36

    defaultConfig {
        applicationId = "id.vibetool.kasir"
        minSdk = 24
        targetSdk = 36
        versionCode = 1
        versionName = "1.0.0"
        // Alamat server bawaan. Kosong berarti pengguna mengisi sendiri saat pertama dibuka.
        buildConfigField("String", "SERVER", "\"${providers.gradleProperty("server").getOrElse("")}\"")
    }
    buildFeatures { buildConfig = true }
    signingConfigs {
        // Kunci rilis hanya dari lingkungan, tidak pernah disimpan di repo.
        System.getenv("KASIR_KEYSTORE")?.let { f ->
            create("rilis") {
                storeFile = file(f)
                storePassword = System.getenv("KASIR_KEYSTORE_PASSWORD")
                keyAlias = System.getenv("KASIR_KEY_ALIAS")
                keyPassword = System.getenv("KASIR_KEY_PASSWORD")
            }
        }
    }
    buildTypes {
        release {
            isMinifyEnabled = false
            signingConfig = signingConfigs.findByName("rilis")
        }
    }
    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    kotlinOptions { jvmTarget = "17" }
}

dependencies {
    implementation("androidx.activity:activity-ktx:1.9.3")
    implementation("androidx.webkit:webkit:1.12.1")
    testImplementation("junit:junit:4.13.2")
}
