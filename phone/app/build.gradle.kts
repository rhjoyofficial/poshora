plugins { id("com.android.application") }

// Where the shop lives: ./gradlew assembleRelease -PposhoraHost=https://...
val host = (findProperty("poshoraHost") as String?).orEmpty().trimEnd('/')

android {
    namespace = "app.poshora.phone"
    compileSdk = 37

    defaultConfig {
        applicationId = "app.poshora.phone"
        minSdk = 26
        // Not 37: from there on Android holds back messages that look like a code for three hours.
        targetSdk = 36
        versionCode = 1
        versionName = "1.0"
        buildConfigField("String", "HOST", "\"$host\"")
    }

    buildTypes {
        debug {
            // The server on this computer, through: adb reverse tcp:43515 tcp:43515
            if (host.isEmpty()) buildConfigField("String", "HOST", "\"http://localhost:43515\"")
        }
        release {
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"))
        }
    }

    buildFeatures { buildConfig = true }
    lint { abortOnError = true; warningsAsErrors = false }
}

// An app with the address of nobody, or one without a lock on the line, is never made.
tasks.matching { it.name == "preReleaseBuild" }.configureEach {
    val address = host
    doFirst { require(address.startsWith("https://")) { "Say the address of the server: -PposhoraHost=https://..." } }
}

dependencies { testImplementation("junit:junit:4.13.2") }
