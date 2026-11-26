plugins {
    java
    id("com.gradleup.shadow") version "8.3.5"
}

group = "com.helzerx"
version = "1.0.0"

java {
    toolchain {
        languageVersion.set(JavaLanguageVersion.of(17))
    }
}

repositories {
    mavenCentral()
    maven("https://repo.papermc.io/repository/maven-public/")
}

dependencies {
    compileOnly("io.papermc.paper:paper-api:1.21.1-R0.1-SNAPSHOT")

    implementation("com.squareup.okhttp3:okhttp:4.12.0")
    implementation("com.squareup.okhttp3:okhttp-sse:4.12.0")
    implementation("com.google.code.gson:gson:2.11.0")
    implementation("net.kyori:adventure-text-minimessage:4.17.0")
    implementation("net.kyori:adventure-platform-bukkit:4.3.4")
}

tasks.shadowJar {
    archiveClassifier.set("")
    relocate("okhttp3", "com.helzerx.libs.okhttp3")
    relocate("okio", "com.helzerx.libs.okio")
    relocate("com.google.gson", "com.helzerx.libs.gson")
    relocate("net.kyori.adventure.platform", "com.helzerx.libs.adventure.platform")
}

tasks.build {
    dependsOn(tasks.shadowJar)
}
